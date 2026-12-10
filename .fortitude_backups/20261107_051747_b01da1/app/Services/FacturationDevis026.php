<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\CreerPieceComptable;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Models\LigneDevisCommercial025;
use App\Models\User;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Facturation des lignes PONCTUELLES d'un devis accepté. La comptabilité émet une facture ordinaire
 * (même action que la saisie manuelle) ; les lignes récurrentes, elles, relèvent du contrat.
 * Une seule facture par devis (contrainte d'unicité), montants repris à l'identique des lignes du devis.
 */
final class FacturationDevis026
{
    /** Devis acceptés ayant au moins une ligne ponctuelle de montant positif, avec leur état de facturation. */
    public function requete(?string $statut = null): Builder
    {
        $ponctuel = DB::table('lignes_devis_commerciaux_025')->where('frequence', 'ponctuel')->groupBy('devis_id')
            ->havingRaw('SUM(total_ht) > 0')->selectRaw('devis_id, SUM(total_ht) AS ponctuel_ht, SUM(total_tva) AS ponctuel_tva');
        $q = DevisCommercial025::query()
            ->joinSub($ponctuel, 'lp', 'lp.devis_id', '=', 'devis_commerciaux_025.id')
            ->leftJoin('facturations_devis_026 as f', 'f.devis_id', '=', 'devis_commerciaux_025.id')
            ->leftJoin('factures as fa', 'fa.id', '=', 'f.facture_id')
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', 'devis_commerciaux_025.client_id')->on('c.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', 'devis_commerciaux_025.prospect_id')->on('p.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->where('devis_commerciaux_025.statut', 'accepte')
            ->select('devis_commerciaux_025.*', 'lp.ponctuel_ht', 'lp.ponctuel_tva', 'f.facture_id', 'fa.numero as facture_numero',
                'c.nom as client_nom', 'p.nom as prospect_nom');
        if ($statut === 'a_facturer') {
            $q->whereNull('f.id');
        } elseif ($statut === 'facture') {
            $q->whereNotNull('f.id');
        }
        return $q->orderByRaw('f.id IS NULL DESC')->orderByDesc('devis_commerciaux_025.id');
    }

    /** @return array{lignes: list<array<string, mixed>>, ht: string, tva: string} */
    public function ponctuel(int $devisId): array
    {
        $lignes = LigneDevisCommercial025::query()->where('devis_id', $devisId)->where('frequence', 'ponctuel')
            ->orderBy('ordre')->get()->map(static fn (LigneDevisCommercial025 $l): array => $l->getAttributes())->all();
        $ht = BigDecimal::zero()->toScale(2);
        $tva = BigDecimal::zero()->toScale(2);
        foreach ($lignes as $l) {
            $ht = $ht->plus($l['total_ht']);
            $tva = $tva->plus($l['total_tva']);
        }
        return ['lignes' => $lignes, 'ht' => (string) $ht, 'tva' => (string) $tva];
    }

    /** Facture liée à un devis, si elle existe. */
    public function factureDe(int $devisId): ?object
    {
        return DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
            ->where('f.devis_id', $devisId)->first(['fa.id', 'fa.numero', 'fa.date_facture', 'f.montant_ht', 'f.montant_tva']);
    }

    /**
     * @param array{numero?: string, date_facture?: string, delai_jours?: mixed, client_id?: mixed,
     *              creer_client?: bool, client_code?: string, client_nom?: ?string} $d
     */
    public function facturer(User $acteur, int $devisId, array $d): Facture
    {
        abort_unless(Gate::forUser($acteur)->allows('create', Facture::class), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        abort_unless(ModulesSocietes022::autoriseDansSociete($acteur, $societe, 'facturation', true), 403);

        $numero = trim((string) ($d['numero'] ?? ''));
        if ($numero === '' || mb_strlen($numero) > 50) {
            throw ValidationException::withMessages(['numero' => 'Numéro de facture obligatoire (50 caractères maximum).']);
        }
        $date = (string) ($d['date_facture'] ?? '');
        $objet = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($objet === false || $objet->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date_facture' => 'Date invalide (AAAA-MM-JJ).']);
        }
        $delai = ($d['delai_jours'] ?? null) === null || $d['delai_jours'] === '' ? null : (int) $d['delai_jours'];
        if ($delai !== null && ($delai < 0 || $delai > 3650)) {
            throw ValidationException::withMessages(['delai_jours' => 'Délai de paiement entre 0 et 3650 jours.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $devisId, $numero, $date, $delai, $d): Facture {
            $devis = DevisCommercial025::query()->whereKey($devisId)->lockForUpdate()->firstOrFail();
            if ($devis->statut !== 'accepte') {
                throw ValidationException::withMessages(['devis' => 'Seul un devis accepté peut être facturé.']);
            }
            $deja = $this->factureDe((int) $devis->id);
            if ($deja !== null) {
                throw ValidationException::withMessages(['devis' => 'Ce devis est déjà facturé (facture '.$deja->numero.').']);
            }
            $ponctuel = $this->ponctuel((int) $devis->id);
            if (BigDecimal::of($ponctuel['ht'])->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Ce devis n’a aucune ligne ponctuelle à facturer.']);
            }
            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas être datée dans le futur.']);
            }
            if ($date < (string) $devis->date_decision) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas précéder l’acceptation du devis ('.$devis->date_decision.').']);
            }
            if (Facture::query()->where('numero', $numero)->exists()) {
                throw ValidationException::withMessages(['numero' => 'Ce numéro de facture existe déjà.']);
            }

            $clientId = $devis->client_id === null ? null : (int) $devis->client_id;
            if ($clientId === null && ($d['client_id'] ?? null) !== null && $d['client_id'] !== '') {
                $trouve = \App\Models\Client::query()->whereKey((int) $d['client_id'])->value('id');
                if ($trouve === null) {
                    throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
                }
                $clientId = (int) $trouve;
            }
            if ($clientId === null) {
                $clientId = app(DevisCommerciaux025::class)->creerClientDepuisProspect($acteur, $societe, $devis, $d);
            }

            $facture = app(CreerPieceComptable::class)->facture([
                'numero' => $numero, 'date_facture' => $date, 'client_id' => $clientId,
                'type_service' => mb_substr('Devis '.$devis->numero.' — '.$devis->objet, 0, 100),
                'periode_facturee' => null, 'montant_ht' => $ponctuel['ht'], 'tva' => $ponctuel['tva'],
                'delai_jours' => $delai, 'origine' => 'facture',
                'observations' => $this->observations($devis, $ponctuel['lignes']),
            ]);
            DB::table('facturations_devis_026')->insert([
                'societe_id' => $societe, 'devis_id' => $devis->id, 'facture_id' => $facture->id,
                'montant_ht' => $ponctuel['ht'], 'montant_tva' => $ponctuel['tva'], 'created_by' => $acteur->id,
            ]);
            if ($devis->client_id === null) {
                $devis->client_id = $clientId;
                $devis->save();
            }
            DB::table('audit_log')->insert([
                'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'facturations_devis_026',
                'row_id' => (int) $devis->id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['devis' => $devis->numero, 'facture' => $facture->numero, 'montant_ht' => $ponctuel['ht'],
                    'montant_tva' => $ponctuel['tva']], JSON_THROW_ON_ERROR),
            ]);
            return $facture;
        });
    }

    /** @param list<array<string, mixed>> $lignes */
    private function observations(DevisCommercial025 $devis, array $lignes): string
    {
        $texte = sprintf("Facture établie depuis le devis %s (révision %d), accepté le %s par %s%s.\nLignes ponctuelles facturées :",
            $devis->numero, $devis->revision, $devis->date_decision, $devis->signataire_client,
            $devis->reference_bon_commande ? ' — bon de commande '.$devis->reference_bon_commande : '');
        foreach ($lignes as $l) {
            $texte .= sprintf("\n- %s : %s × %s, remise %s %% → %s HT (TVA %s)", $l['designation'], $l['quantite'],
                $l['prix_unitaire_ht'], $l['remise_pourcent'], $l['total_ht'], $l['total_tva']);
        }
        return mb_substr($texte, 0, 10000);
    }
}
