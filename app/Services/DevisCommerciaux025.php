<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\GererClient;
use App\Actions\GestionContrats;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\LigneDevisCommercial025;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Models\User;
use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Cycle de vente d'une société : devis → envoi → acceptation (signature) → contrat.
 * Chaque société travaille sur ses propres devis (scope global) ; les montants sont calculés en décimal exact.
 * La table historique `devis` (V2) n'est jamais lue ni écrite ici.
 */
final class DevisCommerciaux025
{
    public const VALIDITE_JOURS = 30;
    public const STATUTS_AFFICHES = ['brouillon', 'envoye', 'accepte', 'refuse', 'expire', 'annule'];

    // ------------------------------------------------------------------ création / modification

    /** @param array<string, mixed> $d @param list<array<string, mixed>> $lignes @param array<string, mixed> $extras */
    public function creer(User $acteur, array $d, array $lignes, array $extras = []): DevisCommercial025
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $entete = $this->normaliserEntete($d, $societe);
        // Sans commercial indiqué, le devis revient au commercial lié au compte connecté (statistiques de performance).
        $entete['commercial_id'] ??= $this->commercialDe($acteur, $societe);
        $calculees = $this->normaliserLignes($lignes, $societe);
        $extras = array_intersect_key($extras, ['devis_parent_id' => 1, 'revision' => 1]);
        for ($essai = 1; ; $essai++) {
            try {
                return DB::transaction(function () use ($acteur, $societe, $entete, $calculees, $extras): DevisCommercial025 {
                    $annee = (int) substr($entete['date_devis'], 0, 4);
                    $sequence = (int) DB::table('devis_commerciaux_025')->where('societe_id', $societe)
                        ->where('annee', $annee)->lockForUpdate()->max('sequence') + 1;
                    $totaux = $this->totauxDe($calculees);
                    $devis = DevisCommercial025::query()->create($entete + $extras + [
                        'annee' => $annee, 'sequence' => $sequence,
                        'numero' => sprintf('DEV-%d-%04d', $annee, $sequence), 'revision' => 1,
                        'total_ht' => $totaux['ht'], 'total_tva' => $totaux['tva'], 'total_ttc' => $totaux['ttc'],
                        'created_by' => $acteur->id,
                    ]);
                    $this->enregistrerLignes((int) $devis->id, $calculees);
                    $devis->refresh();
                    $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'create', null, $devis->getAttributes());
                    return $devis;
                });
            } catch (UniqueConstraintViolationException $e) {
                if ($essai >= 4 || ! str_contains($e->getMessage(), 'uq_025_')) {
                    throw $e; // course sur le numéro : on réessaie avec le numéro suivant.
                }
            }
        }
    }

    /** @param array<string, mixed> $d @param list<array<string, mixed>> $lignes */
    public function modifier(User $acteur, int $id, array $d, array $lignes): DevisCommercial025
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $entete = $this->normaliserEntete($d, $societe);
        $calculees = $this->normaliserLignes($lignes, $societe);
        return DB::transaction(function () use ($societe, $id, $entete, $calculees): DevisCommercial025 {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['brouillon'], 'Seul un devis en brouillon peut être modifié : créez une révision.');
            $avant = $devis->getAttributes();
            $totaux = $this->totauxDe($calculees);
            $devis->fill($entete + ['total_ht' => $totaux['ht'], 'total_tva' => $totaux['tva'], 'total_ttc' => $totaux['ttc']]);
            $devis->save();
            LigneDevisCommercial025::query()->where('devis_id', $devis->id)->delete();
            $this->enregistrerLignes((int) $devis->id, $calculees);
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            return $devis;
        });
    }

    // ------------------------------------------------------------------ transitions

    public function envoyer(User $acteur, int $id): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DB::transaction(function () use ($societe, $id): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['brouillon'], 'Seul un devis en brouillon peut être envoyé.');
            if (LigneDevisCommercial025::query()->where('devis_id', $devis->id)->count() === 0) {
                throw ValidationException::withMessages(['devis' => 'Ajoutez au moins une ligne avant d’envoyer le devis.']);
            }
            if (BigDecimal::of((string) $devis->total_ht)->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Le total hors taxe doit être strictement positif.']);
            }
            $aujourdhui = now()->toDateString();
            if ((string) $devis->date_validite < $aujourdhui) {
                throw ValidationException::withMessages(['devis' => 'La date de validité est dépassée : créez une révision.']);
            }
            $avant = $devis->getAttributes();
            $devis->statut = 'envoye';
            $devis->date_envoi = $aujourdhui;
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            $this->avancerOpportunite($societe, $devis->opportunite_id, 'proposition', false);
        });
    }

    /** @param array{date_decision?: string, signataire_client?: string, reference_bon_commande?: ?string} $d */
    public function accepter(User $acteur, int $id, array $d): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $date = $this->dateValide((string) ($d['date_decision'] ?? now()->toDateString()), 'date_decision');
        $signataire = trim((string) ($d['signataire_client'] ?? ''));
        if (mb_strlen($signataire) < 2 || mb_strlen($signataire) > 150) {
            throw ValidationException::withMessages(['signataire_client' => 'Nom du signataire côté client obligatoire (2 à 150 caractères).']);
        }
        $bon = trim((string) ($d['reference_bon_commande'] ?? ''));
        if (mb_strlen($bon) > 60) {
            throw ValidationException::withMessages(['reference_bon_commande' => '60 caractères maximum.']);
        }
        DB::transaction(function () use ($societe, $id, $date, $signataire, $bon): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['envoye'], 'Seul un devis envoyé peut être accepté.');
            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['date_decision' => 'La date d’acceptation ne peut pas être dans le futur.']);
            }
            if ($date < (string) $devis->date_envoi) {
                throw ValidationException::withMessages(['date_decision' => 'L’acceptation ne peut pas précéder l’envoi du devis.']);
            }
            if ($date > (string) $devis->date_validite) {
                throw ValidationException::withMessages(['date_decision' => 'Le devis n’était plus valide à cette date : créez une révision.']);
            }
            $avant = $devis->getAttributes();
            $devis->fill(['statut' => 'accepte', 'date_decision' => $date, 'signataire_client' => $signataire,
                'reference_bon_commande' => $bon === '' ? null : $bon]);
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            $this->avancerOpportunite($societe, $devis->opportunite_id, 'gagne', true, (string) $devis->total_ht);
        });
    }

    public function refuser(User $acteur, int $id, string $motif, bool $opportunitePerdue = false): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        DB::transaction(function () use ($societe, $id, $motif, $opportunitePerdue): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['envoye'], 'Seul un devis envoyé peut être refusé.');
            $avant = $devis->getAttributes();
            $devis->fill(['statut' => 'refuse', 'date_decision' => now()->toDateString(), 'motif_decision' => $motif]);
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            if ($opportunitePerdue) {
                $this->avancerOpportunite($societe, $devis->opportunite_id, 'perdu', true);
            }
        });
    }

    public function annuler(User $acteur, int $id, string $motif): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        $motif = $this->motif($motif);
        DB::transaction(function () use ($societe, $id, $motif): void {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['brouillon', 'envoye'], 'Un devis accepté ou déjà clôturé ne peut pas être annulé.');
            $avant = $devis->getAttributes();
            $devis->fill(['statut' => 'annule', 'date_decision' => now()->toDateString(), 'motif_decision' => $motif]);
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
        });
    }

    /** Attribue (ou retire) le commercial d'un devis, à tout statut : cela ne change aucune condition commerciale. */
    public function attribuerCommercial(User $acteur, int $id, ?int $commercialId): void
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        DevisCommercial025::query()->findOrFail($id); // 404 d'abord : un devis d'une autre société n'existe pas
        if ($commercialId !== null && ! DB::table('commerciaux')->where('societe_id', $societe)->where('id', $commercialId)->where('actif', 1)->exists()) {
            throw ValidationException::withMessages(['commercial_id' => 'Commercial introuvable ou inactif.']);
        }
        DB::transaction(function () use ($societe, $id, $commercialId): void {
            $devis = $this->verrouiller($id);
            if ($devis->commercial_id === null ? $commercialId === null : (int) $devis->commercial_id === $commercialId) {
                return;
            }
            $avant = $devis->getAttributes();
            $devis->commercial_id = $commercialId;
            $devis->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
        });
    }

    /** Nouvelle révision en brouillon (négociation) : mêmes lignes, nouveau numéro, lien vers le devis d'origine. */
    public function dupliquer(User $acteur, int $id): DevisCommercial025
    {
        $this->exiger($acteur);
        $source = DevisCommercial025::query()->findOrFail($id);
        $lignes = array_map(static fn (array $l): array => [
            'catalogue_reference_id' => $l['catalogue_reference_id'], 'designation' => $l['designation'],
            'frequence' => $l['frequence'], 'quantite' => $l['quantite'], 'prix_unitaire_ht' => $l['prix_unitaire_ht'],
            'remise_pourcent' => $l['remise_pourcent'], 'tva_taux' => $l['tva_taux'],
        ], $this->lignes((int) $source->id));
        $copie = $this->creer($acteur, [
            'opportunite_id' => $source->opportunite_id, 'prospect_id' => $source->prospect_id, 'client_id' => $source->client_id,
            'commercial_id' => $source->commercial_id, 'objet' => $source->objet, 'conditions' => $source->conditions,
            'date_devis' => now()->toDateString(), 'date_validite' => now()->addDays(self::VALIDITE_JOURS)->toDateString(),
        ], $lignes, ['devis_parent_id' => $source->id, 'revision' => (int) $source->revision + 1]);
        return $copie;
    }

    // ------------------------------------------------------------------ conversion en contrat

    /**
     * @param array{periodicite?: string, date_debut?: string, date_fin?: ?string, reference?: string,
     *              client_id?: ?int, creer_client?: bool, client_code?: string, client_nom?: ?string} $o
     */
    public function convertir(User $acteur, int $id, array $o): ContratClient
    {
        $this->exiger($acteur);
        $societe = SocieteActive::id($acteur);
        // La conversion crée un contrat (et éventuellement un client) : droits du module contrats requis,
        // y compris pour un collaborateur d'une société prestataire dont le profil est en lecture seule sur les contrats.
        abort_unless(ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'contrats', true), 403);

        return DB::transaction(function () use ($acteur, $societe, $id, $o): ContratClient {
            $devis = $this->verrouiller($id);
            $this->exigerStatut($devis, ['accepte'], 'Seul un devis accepté peut être converti en contrat.');
            if ($devis->contrat_id !== null) {
                throw ValidationException::withMessages(['devis' => 'Ce devis est déjà converti en contrat.']);
            }
            $lignes = $this->lignes((int) $devis->id);
            if (! CalculDevis025::aRecurrent($lignes)) {
                throw ValidationException::withMessages(['devis' => 'Ce devis ne contient aucune ligne récurrente : il n’y a pas de contrat à créer (facturez les lignes ponctuelles).']);
            }
            $periodicite = (string) ($o['periodicite'] ?? CalculDevis025::periodiciteSuggeree($lignes));
            if (! array_key_exists($periodicite, CalculDevis025::PERIODICITES)) {
                throw ValidationException::withMessages(['periodicite' => 'Périodicité inconnue.']);
            }
            $montant = CalculDevis025::montantParPeriode($lignes, $periodicite);
            if (BigDecimal::of($montant)->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Le montant récurrent calculé est nul : aucun contrat possible.']);
            }
            $debut = $this->dateValide((string) ($o['date_debut'] ?? now()->toDateString()), 'date_debut');
            $fin = ($o['date_fin'] ?? null) === null || $o['date_fin'] === '' ? null : $this->dateValide((string) $o['date_fin'], 'date_fin');
            if ($fin !== null && $fin < $debut) {
                throw ValidationException::withMessages(['date_fin' => 'La fin ne peut pas précéder le début.']);
            }
            $reference = trim((string) ($o['reference'] ?? ''));
            $reference = $reference !== '' ? $reference : 'CTR-'.substr((string) $devis->numero, 4);
            if (mb_strlen($reference) > 60 || ContratClient::query()->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['reference' => 'Référence de contrat vide, trop longue ou déjà utilisée.']);
            }

            $clientId = $devis->client_id !== null ? (int) $devis->client_id : null;
            if ($clientId === null && ($o['client_id'] ?? null) !== null && $o['client_id'] !== '') {
                $clientId = Client::query()->whereKey((int) $o['client_id'])->value('id');
                if ($clientId === null) {
                    throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
                }
                $clientId = (int) $clientId;
            }
            if ($clientId === null) {
                $clientId = $this->creerClientDepuisProspect($acteur, $societe, $devis, $o);
            }

            $ponctuel = CalculDevis025::totalPonctuel($lignes);
            $notes = sprintf('Issu du devis %s (révision %d), accepté le %s par %s.', $devis->numero, $devis->revision,
                $devis->date_decision, $devis->signataire_client);
            if (BigDecimal::of($ponctuel)->isGreaterThan(0)) {
                $notes .= ' Lignes ponctuelles à facturer hors contrat : '.$ponctuel.' HT.';
            }
            $contrat = app(GestionContrats::class)->creer([
                'client_id' => $clientId, 'opportunite_id' => $devis->opportunite_id, 'reference' => $reference,
                'objet' => mb_substr((string) $devis->objet, 0, 200), 'date_debut' => $debut, 'date_fin' => $fin,
                'periodicite' => $periodicite, 'montant_ht_previsionnel' => $montant, 'notes' => $notes,
            ]);
            $avant = $devis->getAttributes();
            $devis->fill(['contrat_id' => $contrat->id, 'client_id' => $clientId])->save();
            $this->auditer($societe, 'devis_commerciaux_025', (int) $devis->id, 'update', $avant, $devis->getAttributes());
            $this->avancerOpportunite($societe, $devis->opportunite_id, 'gagne', true, (string) $devis->total_ht);
            return $contrat;
        });
    }

    // ------------------------------------------------------------------ lecture

    /** @return list<array<string, mixed>> */
    public function lignes(int $devisId): array
    {
        return LigneDevisCommercial025::query()->where('devis_id', $devisId)->orderBy('ordre')->get()
            ->map(static fn (LigneDevisCommercial025 $l): array => $l->getAttributes())->all();
    }

    /** @param array{statut?: ?string, annee?: ?int, opportunite_id?: ?int, q?: ?string} $f */
    public function requete(array $f): Builder
    {
        $q = DevisCommercial025::query()
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', 'devis_commerciaux_025.client_id')->on('c.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', 'devis_commerciaux_025.prospect_id')->on('p.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->select('devis_commerciaux_025.*', 'c.nom as client_nom', 'p.nom as prospect_nom');
        $aujourdhui = now()->toDateString();
        $statut = $f['statut'] ?? null;
        if ($statut === 'expire') {
            $q->where('devis_commerciaux_025.statut', 'envoye')->where('devis_commerciaux_025.date_validite', '<', $aujourdhui);
        } elseif ($statut === 'envoye') {
            $q->where('devis_commerciaux_025.statut', 'envoye')->where('devis_commerciaux_025.date_validite', '>=', $aujourdhui);
        } elseif ($statut !== null && $statut !== '') {
            $q->where('devis_commerciaux_025.statut', $statut);
        }
        if (! empty($f['annee'])) {
            $q->where('devis_commerciaux_025.annee', (int) $f['annee']);
        }
        if (! empty($f['opportunite_id'])) {
            $q->where('devis_commerciaux_025.opportunite_id', (int) $f['opportunite_id']);
        }
        if (! empty($f['q'])) {
            $terme = '%'.addcslashes((string) $f['q'], '%_\\').'%';
            $q->where(static fn ($w) => $w->where('devis_commerciaux_025.numero', 'like', $terme)
                ->orWhere('devis_commerciaux_025.objet', 'like', $terme));
        }
        return $q->orderByDesc('devis_commerciaux_025.id');
    }

    /** Tableau de bord commercial de la société active pour une année. */
    public function synthese(int $annee): array
    {
        $societe = SocieteActive::id(Auth::user());
        return $this->agreger($annee, $societe)[$societe] ?? $this->ligneVide();
    }

    /** Pipeline consolidé (accès groupe) : une ligne par société et un total. Les devis sont tous externes (pas d'intragroupe). */
    public function syntheseGroupe(int $annee): array
    {
        $parSociete = $this->agreger($annee, null);
        $lignes = [];
        $total = $this->ligneVide();
        foreach (DB::table('societes')->orderBy('nom')->get(['id', 'code', 'nom', 'actif']) as $s) {
            $l = $parSociete[(int) $s->id] ?? $this->ligneVide();
            if (! $s->actif && $l['nombre'] === 0) {
                continue;
            }
            $lignes[] = ['id' => (int) $s->id, 'code' => $s->code, 'nom' => $s->nom] + $l;
            foreach (['nombre', 'envoyes', 'acceptes', 'refuses', 'expires', 'en_cours', 'a_facturer', 'a_relancer', 'a_cloturer'] as $k) {
                $total[$k] += $l[$k];
            }
            foreach (['montant_en_cours', 'montant_signe', 'recurrent_mensuel_signe', 'a_facturer_ht'] as $k) {
                $total[$k] = (string) BigDecimal::of($total[$k])->plus($l[$k])->toScale(2);
            }
        }
        $total['taux'] = $this->taux($total['acceptes'], $total['refuses'], $total['expires']);
        return ['lignes' => $lignes, 'total' => $total];
    }

    // ------------------------------------------------------------------ interne

    private function ligneVide(): array
    {
        return ['nombre' => 0, 'envoyes' => 0, 'acceptes' => 0, 'refuses' => 0, 'expires' => 0, 'en_cours' => 0,
            'montant_en_cours' => '0.00', 'montant_signe' => '0.00', 'recurrent_mensuel_signe' => '0.00',
            'delai_moyen_jours' => null, 'a_relancer' => 0, 'taux' => null,
            'a_facturer' => 0, 'a_facturer_ht' => '0.00', 'a_cloturer' => 0];
    }

    private function taux(int $acceptes, int $refuses, int $expires): ?string
    {
        $decides = $acceptes + $refuses + $expires;
        return $decides === 0 ? null : (string) BigDecimal::of($acceptes * 100)->dividedBy($decides, 1, \Brick\Math\RoundingMode::HalfUp);
    }

    /** @return array<int, array<string, mixed>> indexé par société (société active si $societe est renseignée) */
    private function agreger(int $annee, ?int $societe): array
    {
        $du = sprintf('%04d-01-01', $annee);
        $au = sprintf('%04d-12-31', $annee);
        $aujourdhui = now()->toDateString();
        $base = static function (string $alias = 'd') use ($societe, $du, $au) {
            $q = DB::table('devis_commerciaux_025 as '.$alias)->whereBetween($alias.'.date_devis', [$du, $au]);
            return $societe === null ? $q : $q->where($alias.'.societe_id', $societe);
        };
        $sorties = [];
        $lignes = $base()->selectRaw(
            "d.societe_id, CASE WHEN d.statut = 'envoye' AND d.date_validite < ? THEN 'expire' ELSE d.statut END AS st, "
            .'COUNT(*) AS n, SUM(d.total_ht) AS ht, '
            ."AVG(CASE WHEN d.statut = 'accepte' THEN DATEDIFF(d.date_decision, d.date_envoi) END) AS delai",
            [$aujourdhui]
        )->groupBy('d.societe_id', 'st')->get();
        foreach ($lignes as $r) {
            $id = (int) $r->societe_id;
            $sorties[$id] ??= $this->ligneVide();
            $n = (int) $r->n;
            $ht = (string) BigDecimal::of((string) $r->ht)->toScale(2);
            if ($r->st !== 'annule' && $r->st !== 'brouillon') {
                $sorties[$id]['envoyes'] += $n;
            }
            $sorties[$id]['nombre'] += $n;
            match ($r->st) {
                'accepte' => [$sorties[$id]['acceptes'] += $n, $sorties[$id]['montant_signe'] = (string) BigDecimal::of($sorties[$id]['montant_signe'])->plus($ht)->toScale(2),
                    $sorties[$id]['delai_moyen_jours'] = $r->delai === null ? null : (string) BigDecimal::of((string) $r->delai)->toScale(1, \Brick\Math\RoundingMode::HalfUp)],
                'refuse' => $sorties[$id]['refuses'] += $n,
                'expire' => $sorties[$id]['expires'] += $n,
                'envoye' => [$sorties[$id]['en_cours'] += $n, $sorties[$id]['montant_en_cours'] = (string) BigDecimal::of($sorties[$id]['montant_en_cours'])->plus($ht)->toScale(2)],
                default => null,
            };
        }
        $recurrents = $base()->join('lignes_devis_commerciaux_025 as l', 'l.devis_id', '=', 'd.id')
            ->where('d.statut', 'accepte')
            ->selectRaw("d.societe_id, SUM(CASE l.frequence WHEN 'mensuel' THEN l.total_ht WHEN 'trimestriel' THEN l.total_ht / 3 WHEN 'annuel' THEN l.total_ht / 12 ELSE 0 END) AS mensuel")
            ->groupBy('d.societe_id')->get();
        foreach ($recurrents as $r) {
            $id = (int) $r->societe_id;
            $sorties[$id] ??= $this->ligneVide();
            $sorties[$id]['recurrent_mensuel_signe'] = (string) BigDecimal::of((string) $r->mensuel)->toScale(2, \Brick\Math\RoundingMode::HalfUp);
        }
        // Devis acceptés dont les lignes ponctuelles ne sont pas entièrement facturées (acomptes et tranches déduits).
        $ponctuel = DB::table('lignes_devis_commerciaux_025')->where('frequence', 'ponctuel')->groupBy('devis_id')
            ->havingRaw('SUM(total_ht) > 0')->selectRaw('devis_id, SUM(total_ht) AS ht');
        $factures = DB::table('facturations_devis_026')->groupBy('devis_id')->selectRaw('devis_id, SUM(montant_ht) AS fht');
        $aFacturer = $base()->joinSub($ponctuel, 'p', 'p.devis_id', '=', 'd.id')->leftJoinSub($factures, 'f', 'f.devis_id', '=', 'd.id')
            ->where('d.statut', 'accepte')->whereRaw('p.ht - COALESCE(f.fht, 0) > 0')
            ->selectRaw('d.societe_id, COUNT(*) AS n, SUM(p.ht - COALESCE(f.fht, 0)) AS ht')->groupBy('d.societe_id')->get();
        foreach ($aFacturer as $r) {
            $id = (int) $r->societe_id;
            $sorties[$id] ??= $this->ligneVide();
            $sorties[$id]['a_facturer'] = (int) $r->n;
            $sorties[$id]['a_facturer_ht'] = (string) BigDecimal::of((string) $r->ht)->toScale(2);
        }
        // « À relancer » et « à clôturer » : liste de travail du moment (règle partagée), indépendante de l'année affichée.
        foreach (RelancesDevis027::comptesParSociete($societe) as $id => $c) {
            $sorties[$id] ??= $this->ligneVide();
            $sorties[$id]['a_relancer'] = $c['a_relancer'];
            $sorties[$id]['a_cloturer'] = $c['a_cloturer'];
        }
        foreach ($sorties as $id => $l) {
            $sorties[$id]['taux'] = $this->taux($l['acceptes'], $l['refuses'], $l['expires']);
        }
        return $sorties;
    }

    private function commercialDe(User $acteur, int $societe): ?int
    {
        $id = DB::table('commerciaux')->where('societe_id', $societe)->where('user_id', $acteur->id)->where('actif', 1)->value('id');
        return $id === null ? null : (int) $id;
    }

    private function exiger(User $acteur): void
    {
        abort_unless(AccesDevis025::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
    }

    private function verrouiller(int $id): DevisCommercial025
    {
        return DevisCommercial025::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    /** @param list<string> $permis */
    private function exigerStatut(DevisCommercial025 $devis, array $permis, string $message): void
    {
        if (! in_array((string) $devis->statut, $permis, true)) {
            throw ValidationException::withMessages(['devis' => $message]);
        }
    }

    private function motif(string $motif): string
    {
        $motif = trim($motif);
        if (mb_strlen($motif) < 5 || mb_strlen($motif) > 200) {
            throw ValidationException::withMessages(['motif' => 'Motif obligatoire (5 à 200 caractères).']);
        }
        return $motif;
    }

    private function dateValide(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    private function normaliserEntete(array $d, int $societe): array
    {
        $objet = trim((string) ($d['objet'] ?? ''));
        if ($objet === '' || mb_strlen($objet) > 200) {
            throw ValidationException::withMessages(['objet' => 'Objet obligatoire (200 caractères maximum).']);
        }
        $dateDevis = $this->dateValide((string) ($d['date_devis'] ?? ''), 'date_devis');
        $validite = $this->dateValide((string) ($d['date_validite'] ?? ''), 'date_validite');
        if ($validite < $dateDevis) {
            throw ValidationException::withMessages(['date_validite' => 'La validité ne peut pas précéder la date du devis.']);
        }
        $conditions = isset($d['conditions']) ? trim((string) $d['conditions']) : null;
        if ($conditions !== null && mb_strlen($conditions) > 5000) {
            throw ValidationException::withMessages(['conditions' => '5000 caractères maximum.']);
        }
        $opportuniteId = $this->entier($d['opportunite_id'] ?? null);
        $prospectId = $this->entier($d['prospect_id'] ?? null);
        $clientId = $this->entier($d['client_id'] ?? null);
        if ($opportuniteId !== null) {
            $opportunite = Opportunite::query()->find($opportuniteId);
            if ($opportunite === null) {
                throw ValidationException::withMessages(['opportunite_id' => 'Opportunité introuvable.']);
            }
            $prospectId = (int) $opportunite->prospect_id;
        }
        if ($prospectId !== null) {
            $prospect = Prospect::query()->find($prospectId);
            if ($prospect === null) {
                throw ValidationException::withMessages(['prospect_id' => 'Prospect introuvable.']);
            }
            $clientId ??= $prospect->client_id === null ? null : (int) $prospect->client_id;
        }
        if ($clientId !== null && ! Client::query()->whereKey($clientId)->exists()) {
            throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
        }
        if ($prospectId === null && $clientId === null) {
            throw ValidationException::withMessages(['client_id' => 'Choisissez une opportunité, un prospect ou un client.']);
        }
        $commercialId = $this->entier($d['commercial_id'] ?? null);
        if ($commercialId !== null && ! DB::table('commerciaux')->where('societe_id', $societe)->where('id', $commercialId)->where('actif', 1)->exists()) {
            throw ValidationException::withMessages(['commercial_id' => 'Commercial introuvable ou inactif.']);
        }
        return ['opportunite_id' => $opportuniteId, 'prospect_id' => $prospectId, 'client_id' => $clientId,
            'commercial_id' => $commercialId, 'objet' => $objet, 'date_devis' => $dateDevis, 'date_validite' => $validite,
            'conditions' => $conditions === '' ? null : $conditions];
    }

    private function entier(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }

    /**
     * @param list<array<string, mixed>> $lignes
     * @return list<array<string, mixed>>
     */
    private function normaliserLignes(array $lignes, int $societe): array
    {
        if ($lignes === [] || count($lignes) > 50) {
            throw ValidationException::withMessages(['lignes' => 'Entre 1 et 50 lignes sont requises.']);
        }
        $sorties = [];
        $i = 0;
        foreach (array_values($lignes) as $l) {
            $cle = 'lignes.'.$i;
            $designation = trim((string) ($l['designation'] ?? ''));
            if ($designation === '' || mb_strlen($designation) > 200) {
                throw ValidationException::withMessages([$cle.'.designation' => 'Désignation obligatoire (200 caractères maximum).']);
            }
            $frequence = (string) ($l['frequence'] ?? 'ponctuel');
            if (! in_array($frequence, CalculDevis025::FREQUENCES, true)) {
                throw ValidationException::withMessages([$cle.'.frequence' => 'Fréquence inconnue.']);
            }
            try {
                $quantite = BigDecimal::of((string) ($l['quantite'] ?? ''))->toScale(2);
                $prix = BigDecimal::of((string) ($l['prix_unitaire_ht'] ?? ''))->toScale(2);
                $remise = BigDecimal::of((string) ($l['remise_pourcent'] ?? '0'))->toScale(2);
                $tva = BigDecimal::of((string) ($l['tva_taux'] ?? '0'))->toScale(4);
            } catch (MathException) {
                throw ValidationException::withMessages([$cle.'.quantite' => 'Montants invalides (2 décimales maximum, TVA à 4).']);
            }
            if ($quantite->isLessThanOrEqualTo(0) || $quantite->isGreaterThan('9999999999.99')) {
                throw ValidationException::withMessages([$cle.'.quantite' => 'La quantité doit être strictement positive.']);
            }
            if ($prix->isLessThan(0) || $prix->isGreaterThan('9999999999999.99')) {
                throw ValidationException::withMessages([$cle.'.prix_unitaire_ht' => 'Le prix unitaire doit être positif.']);
            }
            if ($remise->isLessThan(0) || $remise->isGreaterThan(100)) {
                throw ValidationException::withMessages([$cle.'.remise_pourcent' => 'La remise doit être comprise entre 0 et 100 %.']);
            }
            if ($tva->isLessThan(0) || $tva->isGreaterThan(1)) {
                throw ValidationException::withMessages([$cle.'.tva_pourcent' => 'La TVA doit être comprise entre 0 et 100 %.']);
            }
            $reference = $this->entier($l['catalogue_reference_id'] ?? null);
            if ($reference !== null && ! DB::table('catalogue_references_021')->where('societe_id', $societe)->where('id', $reference)->exists()) {
                throw ValidationException::withMessages([$cle.'.catalogue_reference_id' => 'Référence du catalogue introuvable.']);
            }
            $calcul = CalculDevis025::ligne((string) $quantite, (string) $prix, (string) $remise, (string) $tva);
            $sorties[] = ['ordre' => ++$i, 'catalogue_reference_id' => $reference, 'designation' => $designation,
                'frequence' => $frequence, 'quantite' => (string) $quantite, 'prix_unitaire_ht' => (string) $prix,
                'remise_pourcent' => (string) $remise, 'tva_taux' => (string) $tva,
                'total_ht' => $calcul['ht'], 'total_tva' => $calcul['tva']];
        }
        return $sorties;
    }

    /** @param list<array<string, mixed>> $calculees @return array{ht: string, tva: string, ttc: string} */
    private function totauxDe(array $calculees): array
    {
        return CalculDevis025::totaux(array_map(static fn (array $l): array => ['ht' => $l['total_ht'], 'tva' => $l['total_tva']], $calculees));
    }

    /** @param list<array<string, mixed>> $calculees */
    private function enregistrerLignes(int $devisId, array $calculees): void
    {
        foreach ($calculees as $l) {
            LigneDevisCommercial025::query()->create($l + ['devis_id' => $devisId]);
        }
    }

    public function creerClientDepuisProspect(User $acteur, int $societe, DevisCommercial025 $devis, array $o): int
    {
        if (! (bool) ($o['creer_client'] ?? false)) {
            throw ValidationException::withMessages(['client_id' => 'Choisissez un client existant ou demandez la création du client.']);
        }
        // Règle de la matrice de droits existante : seule la direction crée un client.
        abort_unless(Gate::forUser($acteur)->allows('create', Client::class)
            && ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'clients', true), 403);
        $prospect = $devis->prospect_id === null ? null : Prospect::query()->find((int) $devis->prospect_id);
        if ($prospect === null) {
            throw ValidationException::withMessages(['client_id' => 'Aucun prospect à transformer en client.']);
        }
        $code = trim((string) ($o['client_code'] ?? ''));
        if ($code === '' || mb_strlen($code) > 20 || Client::query()->where('code', $code)->exists()) {
            throw ValidationException::withMessages(['client_code' => 'Code client obligatoire (20 caractères maximum) et unique.']);
        }
        $nom = trim((string) ($o['client_nom'] ?? '')) !== '' ? trim((string) $o['client_nom']) : (string) $prospect->nom;
        $client = app(GererClient::class)->creer([
            'code' => $code, 'nom' => mb_substr($nom, 0, 200), 'telephone' => $prospect->telephone, 'email' => $prospect->email,
            'observations' => 'Créé depuis le devis '.$devis->numero.'.', 'actif' => true,
        ]);
        if ($prospect->client_id === null) {
            $avant = $prospect->getAttributes();
            $prospect->client_id = $client->id;
            $prospect->save();
            $this->auditer($societe, 'prospects', (int) $prospect->id, 'update', $avant, $prospect->getAttributes());
        }
        return (int) $client->id;
    }

    /** Fait progresser l'opportunité liée (jamais en arrière, sauf perte explicite) et la journalise. */
    private function avancerOpportunite(int $societe, mixed $opportuniteId, string $etape, bool $force, ?string $montant = null): void
    {
        if ($opportuniteId === null) {
            return;
        }
        $o = Opportunite::query()->whereKey((int) $opportuniteId)->lockForUpdate()->first();
        if ($o === null || $o->etape === $etape) {
            return;
        }
        $ordre = ['qualification' => 1, 'proposition' => 2, 'negociation' => 3, 'gagne' => 4, 'perdu' => 4];
        if (! $force && ($ordre[$o->etape] ?? 0) >= ($ordre[$etape] ?? 0)) {
            return;
        }
        if ($o->etape === 'gagne' && $etape === 'perdu') {
            return; // une affaire gagnée ne devient jamais perdue automatiquement.
        }
        $avant = $o->getAttributes();
        $o->etape = $etape;
        if ($etape === 'gagne') {
            $o->probabilite = 100;
            if ($montant !== null) {
                $o->montant_estime_ht = $montant;
            }
        } elseif ($etape === 'perdu') {
            $o->probabilite = 0;
        }
        $o->save();
        $this->auditer($societe, 'opportunites', (int) $o->id, 'update', $avant, $o->getAttributes());
    }

    /** @param array<string, mixed>|null $avant @param array<string, mixed> $apres */
    private function auditer(int $societe, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => Auth::id(), 'table_name' => $table, 'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
