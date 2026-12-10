# Livraison 026 — Facturation des devis et performance commerciale

Installation : voir GUIDE_026_FACTURATION_ET_PERFORMANCE.md.
1. `php apply_patch.php livraison_026_facturation_et_performance.md`
2. `php artisan migrate`
3. `php apply_edits_026.php`
4. `php apply_nav_026.php`

### FILE: database/migrations/2026_11_04_026000_create_facturations_devis_026.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lien entre un devis accepté et la facture émise pour ses lignes ponctuelles.
 * Un devis ne donne lieu qu'à UNE facture de ses lignes ponctuelles, et une facture ne provient que d'un seul devis.
 * La facture reste une facture ordinaire (table `factures`) : ce lien ne la modifie pas.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('facturations_devis_026', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('devis_id');
            $t->unsignedBigInteger('facture_id');
            $t->decimal('montant_ht', 15, 2);
            $t->decimal('montant_tva', 15, 2);
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique('devis_id', 'uq_026_devis');
            $t->unique('facture_id', 'uq_026_facture');
            $t->index('societe_id', 'ix_026_societe');
            $t->foreign('societe_id', 'fk_026_societe')->references('id')->on('societes');
            $t->foreign('devis_id', 'fk_026_devis')->references('id')->on('devis_commerciaux_025');
            $t->foreign('facture_id', 'fk_026_facture')->references('id')->on('factures');
            $t->foreign('created_by', 'fk_026_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE facturations_devis_026 ADD CONSTRAINT chk_026_montants CHECK (montant_ht > 0 AND montant_tva >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('facturations_devis_026');
    }
};
```

### FILE: app/Support/PerformanceDevisNatifs026.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Intègre les devis commerciaux natifs (025) au calcul de performance 021K, à côté des devis et proformas historiques.
 * - Cohorte « devis » : devis émis (envoyé, accepté, refusé) datés de la période, état actuel (même convention que la V2).
 * - Production signée : devis acceptés dont la DATE D'ACCEPTATION tombe dans la période (HT) = équivalent d'une proforma validée.
 * - Attribution : commercial explicite du devis ; sans commercial, le document est « non attribué » (jamais imputé par défaut).
 * - Filtre d'agence : agence du client ; sans client, le devis est exclu d'un filtre d'agence (même règle que les prospects).
 */
final class PerformanceDevisNatifs026
{
    /**
     * @param array<int, object> $lignes lignes par commercial (objets modifiés en place)
     * @param array<string, int> $nonAttribues
     */
    public static function integrer(int $societe, string $debut, string $fin, ?int $agence, array $lignes, array &$nonAttribues): void
    {
        foreach (self::cohorte($societe, $debut, $fin, $agence) as $r) {
            $id = $r->vendeur === null ? null : (int) $r->vendeur;
            if ($id !== null && isset($lignes[$id])) {
                $lignes[$id]->devis += (int) $r->n;
                $lignes[$id]->devis_valides += (int) $r->acceptes;
            } else {
                $nonAttribues['devis'] += (int) $r->n;
            }
        }
        foreach (self::signes($societe, $debut, $fin, $agence) as $r) {
            $id = $r->vendeur === null ? null : (int) $r->vendeur;
            if ($id !== null && isset($lignes[$id])) {
                $lignes[$id]->natifs_acceptes += (int) $r->n;
                $lignes[$id]->natifs_ht = self::plus((string) $lignes[$id]->natifs_ht, (string) $r->ht);
            } else {
                $nonAttribues['proformas'] += (int) $r->n;
            }
        }
        foreach (self::recurrent($societe, $debut, $fin, $agence) as $r) {
            $id = $r->vendeur === null ? null : (int) $r->vendeur;
            if ($id !== null && isset($lignes[$id])) {
                $lignes[$id]->natifs_recurrent = self::plus((string) $lignes[$id]->natifs_recurrent, (string) $r->mensuel);
            }
        }
    }

    /**
     * Ajoute la production signée native à la série mensuelle de la V2.
     *
     * @param iterable<object> $mensuels objets {mois, annee, montant}
     * @return list<object>
     */
    public static function fusionnerMensuels(iterable $mensuels, int $societe, string $debut, string $fin, ?int $agence): array
    {
        $parMois = [];
        foreach ($mensuels as $m) {
            $parMois[sprintf('%04d-%02d', $m->annee, $m->mois)] = (object) ['mois' => (int) $m->mois, 'annee' => (int) $m->annee, 'montant' => (string) $m->montant];
        }
        $natifs = self::base($societe, $agence)->where('d.statut', 'accepte')->whereBetween('d.date_decision', [$debut, $fin])
            ->selectRaw('YEAR(d.date_decision) AS annee, MONTH(d.date_decision) AS mois, SUM(d.total_ht) AS montant')
            ->groupByRaw('YEAR(d.date_decision), MONTH(d.date_decision)')->get();
        foreach ($natifs as $r) {
            $cle = sprintf('%04d-%02d', $r->annee, $r->mois);
            $parMois[$cle] ??= (object) ['mois' => (int) $r->mois, 'annee' => (int) $r->annee, 'montant' => '0.00'];
            $parMois[$cle]->montant = self::plus((string) $parMois[$cle]->montant, (string) $r->montant);
        }
        ksort($parMois);
        return array_values($parMois);
    }

    private static function base(int $societe, ?int $agence)
    {
        $q = DB::table('devis_commerciaux_025 as d')
            ->leftJoin('clients as c', static function ($j): void {
                $j->on('c.id', '=', 'd.client_id')->on('c.societe_id', '=', 'd.societe_id');
            })->where('d.societe_id', $societe);
        if ($agence !== null) {
            $q->where('c.agence_id', $agence);
        }
        return $q;
    }

    private static function cohorte(int $societe, string $debut, string $fin, ?int $agence)
    {
        return self::base($societe, $agence)->whereBetween('d.date_devis', [$debut, $fin])
            ->whereIn('d.statut', ['envoye', 'accepte', 'refuse'])
            ->selectRaw("d.commercial_id AS vendeur, COUNT(*) AS n, SUM(CASE WHEN d.statut = 'accepte' THEN 1 ELSE 0 END) AS acceptes")
            ->groupBy('d.commercial_id')->get();
    }

    private static function signes(int $societe, string $debut, string $fin, ?int $agence)
    {
        return self::base($societe, $agence)->where('d.statut', 'accepte')->whereBetween('d.date_decision', [$debut, $fin])
            ->selectRaw('d.commercial_id AS vendeur, COUNT(*) AS n, SUM(d.total_ht) AS ht')->groupBy('d.commercial_id')->get();
    }

    private static function recurrent(int $societe, string $debut, string $fin, ?int $agence)
    {
        return self::base($societe, $agence)->join('lignes_devis_commerciaux_025 as l', 'l.devis_id', '=', 'd.id')
            ->where('d.statut', 'accepte')->whereBetween('d.date_decision', [$debut, $fin])
            ->selectRaw("d.commercial_id AS vendeur, SUM(CASE l.frequence WHEN 'mensuel' THEN l.total_ht WHEN 'trimestriel' THEN l.total_ht / 3 WHEN 'annuel' THEN l.total_ht / 12 ELSE 0 END) AS mensuel")
            ->groupBy('d.commercial_id')->get();
    }

    private static function plus(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2, RoundingMode::HalfUp);
    }
}
```

### FILE: app/Services/FacturationDevis026.php | MODE: create
```php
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
```

### FILE: app/Services/DevisCommerciaux025.php | MODE: replace
```php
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
            foreach (['nombre', 'envoyes', 'acceptes', 'refuses', 'expires', 'en_cours', 'a_facturer'] as $k) {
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
            'a_facturer' => 0, 'a_facturer_ht' => '0.00'];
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
            ."SUM(CASE WHEN d.statut = 'envoye' AND d.date_validite >= ? AND d.date_validite <= ? THEN 1 ELSE 0 END) AS relance, "
            ."AVG(CASE WHEN d.statut = 'accepte' THEN DATEDIFF(d.date_decision, d.date_envoi) END) AS delai",
            [$aujourdhui, $aujourdhui, now()->addDays(7)->toDateString()]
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
            $sorties[$id]['a_relancer'] += (int) $r->relance;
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
        // Devis acceptés dont les lignes ponctuelles n'ont pas encore été facturées.
        $ponctuel = DB::table('lignes_devis_commerciaux_025')->where('frequence', 'ponctuel')->groupBy('devis_id')
            ->havingRaw('SUM(total_ht) > 0')->selectRaw('devis_id, SUM(total_ht) AS ht');
        $aFacturer = $base()->joinSub($ponctuel, 'p', 'p.devis_id', '=', 'd.id')->where('d.statut', 'accepte')
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('facturations_devis_026 as f')->whereColumn('f.devis_id', 'd.id'))
            ->selectRaw('d.societe_id, COUNT(*) AS n, SUM(p.ht) AS ht')->groupBy('d.societe_id')->get();
        foreach ($aFacturer as $r) {
            $id = (int) $r->societe_id;
            $sorties[$id] ??= $this->ligneVide();
            $sorties[$id]['a_facturer'] = (int) $r->n;
            $sorties[$id]['a_facturer_ht'] = (string) BigDecimal::of((string) $r->ht)->toScale(2);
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
```

### FILE: app/Http/Requests/FacturerDevis026Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesComptable;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class FacturerDevis026Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesComptable::ecrire($this->user());
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'numero' => ['required', 'string', 'max:50', Rule::unique('factures', 'numero')->where('societe_id', $societe)],
            'date_facture' => ['required', 'date_format:Y-m-d'],
            'delai_jours' => ['nullable', 'integer', 'between:0,3650'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'creer_client' => ['nullable', 'boolean'],
            'client_code' => ['nullable', 'string', 'max:20'],
            'client_nom' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return ['numero.unique' => 'Ce numéro de facture existe déjà.'];
    }
}
```

### FILE: app/Http/Controllers/FacturationDevis026Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\FacturerDevis026Request;
use App\Models\Client;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Models\Prospect;
use App\Services\FacturationDevis026;
use App\Support\AccesComptable;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class FacturationDevis026Controller extends Controller
{
    public function index(Request $request, FacturationDevis026 $service): View
    {
        abort_unless(AccesComptable::voir($request->user()), 403);
        $f = $request->validate(['statut' => ['nullable', Rule::in(['a_facturer', 'facture'])]]);
        $statut = $request->has('statut') ? ($f['statut'] ?? null) : 'a_facturer';
        return view('devis026.liste', [
            'devis' => $service->requete($statut)->paginate(25)->withQueryString(),
            'statut' => $statut,
            'peutEcrire' => AccesComptable::ecrire($request->user()),
        ]);
    }

    public function create(Request $request, int $devis, FacturationDevis026 $service): View|RedirectResponse
    {
        abort_unless(AccesComptable::ecrire($request->user()), 403);
        $d = $service->requete()->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        if ($d->facture_id !== null) {
            return redirect()->route('factures.devis.index')->withErrors(['devis' => 'Ce devis est déjà facturé (facture '.$d->facture_numero.').']);
        }
        $societe = SocieteActive::id($request->user());
        return view('devis026.facturer', [
            'devis' => $d, 'ponctuel' => $service->ponctuel($devis),
            'clients' => $d->client_id === null ? Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']) : collect(),
            'prospect' => $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id),
            'peutCreerClient' => Gate::forUser($request->user())->allows('create', Client::class)
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'clients', true),
        ]);
    }

    public function store(FacturerDevis026Request $request, int $devis, FacturationDevis026 $service): RedirectResponse
    {
        $facture = $service->facturer($request->user(), $devis, $request->validated() + ['creer_client' => $request->boolean('creer_client')]);
        return redirect()->route('factures.show', $facture->id)->with('succes', 'Facture '.$facture->numero.' créée à partir du devis.');
    }
}
```

### FILE: app/Http/Controllers/DevisCommerciaux025Controller.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AccepterDevis025Request;
use App\Http\Requests\AnnulerDevis025Request;
use App\Http\Requests\ConvertirDevis025Request;
use App\Http\Requests\EnregistrerDevis025Request;
use App\Http\Requests\RefuserDevis025Request;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Opportunite;
use App\Models\Prospect;
use App\Services\DevisCommerciaux025;
use App\Support\AccesDevis025;
use App\Support\CalculDevis025;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class DevisCommerciaux025Controller extends Controller
{
    public function index(Request $request, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $f = $request->validate([
            'statut' => ['nullable', Rule::in(DevisCommerciaux025::STATUTS_AFFICHES)],
            'annee' => ['nullable', 'integer', 'between:2000,2100'],
            'opportunite_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $annee = (int) ($f['annee'] ?? date('Y'));
        // « annee » absent = année en cours ; « annee » vide = toutes les années pour la liste.
        $anneeListe = $request->has('annee') ? ($f['annee'] ?? null) : $annee;
        return view('devis025.index', [
            'devis' => $service->requete(['annee' => $anneeListe] + $f)->paginate(25)->withQueryString(),
            'synthese' => $service->synthese($annee),
            'annee' => $annee, 'filtres' => $f,
            'statuts' => DevisCommerciaux025::STATUTS_AFFICHES,
            'peutEcrire' => AccesDevis025::ecrire($request->user()),
        ]);
    }

    public function create(Request $request): View
    {
        abort_unless(AccesDevis025::ecrire($request->user()), 403);
        $prefill = ['objet' => '', 'opportunite_id' => null, 'date_devis' => now()->toDateString(),
            'date_validite' => now()->addDays(DevisCommerciaux025::VALIDITE_JOURS)->toDateString(),
            'conditions' => "Paiement : à définir.\nDélai de réalisation : à définir.", 'lignes' => []];
        $opportunite = $request->integer('opportunite');
        if ($opportunite > 0 && ($o = Opportunite::query()->find($opportunite)) !== null) {
            $prefill['objet'] = (string) $o->titre;
            $prefill['opportunite_id'] = (int) $o->id;
        }
        return view('devis025.formulaire', $this->donneesFormulaire($request) + ['devis' => null, 'valeurs' => $prefill]);
    }

    public function store(EnregistrerDevis025Request $request, DevisCommerciaux025 $service): RedirectResponse
    {
        [$entete, $lignes] = $request->donnees();
        $devis = $service->creer($request->user(), $entete, $lignes);
        return redirect()->route('commercial.devis.show', $devis->id)->with('succes', 'Devis '.$devis->numero.' enregistré en brouillon.');
    }

    public function show(Request $request, int $devis, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $d = $service->requete([])->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        $lignes = $service->lignes($devis);
        $peutEcrire = AccesDevis025::ecrire($request->user());
        $recurrent = CalculDevis025::aRecurrent($lignes);
        $societe = SocieteActive::id($request->user());
        $apercu = [];
        if ($recurrent) {
            foreach (array_keys(CalculDevis025::PERIODICITES) as $p) {
                $apercu[$p] = CalculDevis025::montantParPeriode($lignes, $p);
            }
        }
        return view('devis025.show', [
            'devis' => $d, 'lignes' => $lignes, 'peutEcrire' => $peutEcrire, 'statutEffectif' => $d->statutEffectif(),
            'opportunite' => $d->opportunite_id === null ? null : Opportunite::query()->find((int) $d->opportunite_id),
            'contrat' => $d->contrat_id === null ? null : ContratClient::query()->find((int) $d->contrat_id),
            'parent' => $d->devis_parent_id === null ? null : DevisCommercial025::query()->find((int) $d->devis_parent_id),
            'recurrent' => $recurrent, 'apercu' => $apercu,
            'periodiciteSuggeree' => CalculDevis025::periodiciteSuggeree($lignes),
            'ponctuel' => CalculDevis025::totalPonctuel($lignes),
            'peutConvertir' => $peutEcrire && $d->statut === 'accepte' && $d->contrat_id === null && $recurrent
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'contrats', true),
            'peutCreerClient' => Gate::forUser($request->user())->allows('create', Client::class)
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'clients', true),
            'prospect' => $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id),
            'clients' => $d->client_id === null && $peutEcrire ? Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']) : collect(),
            'commerciaux' => $peutEcrire ? DB::table('commerciaux')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'nom']) : collect(),
            'commercialNom' => $d->commercial_id === null ? null : DB::table('commerciaux')->where('societe_id', $societe)->where('id', $d->commercial_id)->value('nom'),
            'facturation' => $d->statut === 'accepte'
                ? ['ponctuel' => app(\App\Services\FacturationDevis026::class)->ponctuel($devis), 'facture' => app(\App\Services\FacturationDevis026::class)->factureDe($devis)]
                : ['ponctuel' => ['lignes' => [], 'ht' => '0.00', 'tva' => '0.00'], 'facture' => null],
            'peutFacturer' => \App\Support\AccesComptable::ecrire($request->user())
                && ModulesSocietes022::autoriseDansSociete($request->user(), $societe, 'facturation', true),
        ]);
    }

    public function edit(Request $request, int $devis, DevisCommerciaux025 $service): View|RedirectResponse
    {
        abort_unless(AccesDevis025::ecrire($request->user()), 403);
        $d = DevisCommercial025::query()->findOrFail($devis);
        if ($d->statut !== 'brouillon') {
            return redirect()->route('commercial.devis.show', $devis)->withErrors(['devis' => 'Seul un devis en brouillon se modifie : créez une révision.']);
        }
        $valeurs = ['objet' => $d->objet, 'opportunite_id' => $d->opportunite_id, 'prospect_id' => $d->prospect_id,
            'client_id' => $d->client_id, 'commercial_id' => $d->commercial_id, 'date_devis' => (string) $d->date_devis,
            'date_validite' => (string) $d->date_validite, 'conditions' => $d->conditions,
            'lignes' => array_map(static fn (array $l): array => $l + [
                'tva_pourcent' => (string) BigDecimal::of((string) $l['tva_taux'])->multipliedBy('100')->toScale(2, RoundingMode::HalfUp),
            ], $service->lignes($devis))];
        return view('devis025.formulaire', $this->donneesFormulaire($request) + ['devis' => $d, 'valeurs' => $valeurs]);
    }

    public function update(EnregistrerDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        [$entete, $lignes] = $request->donnees();
        $d = $service->modifier($request->user(), $devis, $entete, $lignes);
        return redirect()->route('commercial.devis.show', $d->id)->with('succes', 'Devis '.$d->numero.' mis à jour.');
    }

    public function envoyer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->envoyer($request->user(), $devis);
        return $this->retour($devis, 'Devis marqué comme envoyé.');
    }

    public function accepter(AccepterDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->accepter($request->user(), $devis, $request->validated());
        return $this->retour($devis, 'Devis accepté. Vous pouvez maintenant le convertir en contrat.');
    }

    public function refuser(RefuserDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->refuser($request->user(), $devis, (string) $request->validated('motif'), $request->boolean('opportunite_perdue'));
        return $this->retour($devis, 'Devis refusé par le client.');
    }

    public function annuler(AnnulerDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $service->annuler($request->user(), $devis, (string) $request->validated('motif'));
        return $this->retour($devis, 'Devis annulé.');
    }

    public function attribuer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $v = $request->validate(['commercial_id' => ['nullable', 'integer']]);
        $service->attribuerCommercial($request->user(), $devis, ($v['commercial_id'] ?? null) === null ? null : (int) $v['commercial_id']);
        return $this->retour($devis, 'Commercial en charge enregistré.');
    }

    public function dupliquer(Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $copie = $service->dupliquer($request->user(), $devis);
        return redirect()->route('commercial.devis.edit', $copie->id)
            ->with('succes', 'Révision '.$copie->numero.' créée en brouillon : ajustez-la puis envoyez-la.');
    }

    public function convertir(ConvertirDevis025Request $request, int $devis, DevisCommerciaux025 $service): RedirectResponse
    {
        $contrat = $service->convertir($request->user(), $devis, $request->validated() + ['creer_client' => $request->boolean('creer_client')]);
        return redirect()->route('contrats.show', $contrat->id)->with('succes', 'Contrat '.$contrat->reference.' créé en brouillon à partir du devis.');
    }

    public function imprimer(Request $request, int $devis, DevisCommerciaux025 $service): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $d = $service->requete([])->where('devis_commerciaux_025.id', $devis)->firstOrFail();
        $societe = SocieteActive::id($request->user());
        $prospect = $d->prospect_id === null ? null : Prospect::query()->find((int) $d->prospect_id);
        $client = $d->client_id === null ? null : Client::query()->find((int) $d->client_id);
        return view('devis025.imprimer', [
            'devis' => $d, 'lignes' => $service->lignes($devis), 'statutEffectif' => $d->statutEffectif(),
            'societeNom' => (string) DB::table('societes')->where('id', $societe)->value('nom'),
            'destinataire' => $client ?? $prospect,
            'contactNom' => $prospect?->contact_nom,
        ]);
    }

    private function retour(int $devis, string $message): RedirectResponse
    {
        return redirect()->route('commercial.devis.show', $devis)->with('succes', $message);
    }

    /** @return array<string, mixed> */
    private function donneesFormulaire(Request $request): array
    {
        $societe = SocieteActive::id($request->user());
        return [
            'opportunites' => DB::table('opportunites as o')->join('prospects as p', 'p.id', '=', 'o.prospect_id')
                ->where('o.societe_id', $societe)->whereNotIn('o.etape', ['gagne', 'perdu'])
                ->orderByDesc('o.id')->limit(200)->get(['o.id', 'o.titre', 'p.nom as prospect']),
            'prospects' => Prospect::query()->orderBy('nom')->limit(300)->get(['id', 'nom']),
            'clients' => Client::query()->where('actif', 1)->orderBy('nom')->limit(500)->get(['id', 'code', 'nom']),
            'commerciaux' => DB::table('commerciaux')->where('societe_id', $societe)->where('actif', 1)->orderBy('nom')->get(['id', 'nom']),
            'catalogue' => DB::table('catalogue_references_021')->where('societe_id', $societe)->where('actif', 1)
                ->orderBy('nom')->limit(500)->get(['id', 'code', 'nom', 'frequence', 'prix_ht', 'tva_taux']),
            'frequences' => CalculDevis025::FREQUENCES,
        ];
    }
}
```

### FILE: routes/facturation026.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\FacturationDevis026Controller as Facturation;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:). Le chemin « /facturation/devis » évite tout conflit avec « /factures/{facture} » ;
// les noms « factures.devis.* » rattachent ces routes au module « facturation » du commutateur 022.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('facturation/devis')->name('factures.devis.')->group(function (): void {
        Route::get('/', [Facturation::class, 'index'])->name('index');
        Route::get('/{devis}/nouvelle', [Facturation::class, 'create'])->whereNumber('devis')->name('create');
        Route::post('/{devis}', [Facturation::class, 'store'])->whereNumber('devis')->name('store');
    });
```

### FILE: routes/devis025.php | MODE: replace
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\DevisCommerciaux025Controller as Devis;
use App\Http\Controllers\PipelineGroupe025Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
// Les noms « commercial.devis.* » rattachent ces routes au module « commercial » du commutateur 022.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class])->group(function (): void {
    Route::middleware('throttle:60,1')->prefix('commercial/devis')->name('commercial.devis.')->group(function (): void {
        Route::get('/', [Devis::class, 'index'])->name('index');
        Route::get('/nouveau', [Devis::class, 'create'])->name('create');
        Route::post('/', [Devis::class, 'store'])->name('store');
        Route::get('/{devis}', [Devis::class, 'show'])->whereNumber('devis')->name('show');
        Route::get('/{devis}/modifier', [Devis::class, 'edit'])->whereNumber('devis')->name('edit');
        Route::put('/{devis}', [Devis::class, 'update'])->whereNumber('devis')->name('update');
        Route::post('/{devis}/envoyer', [Devis::class, 'envoyer'])->whereNumber('devis')->name('envoyer');
        Route::post('/{devis}/accepter', [Devis::class, 'accepter'])->whereNumber('devis')->name('accepter');
        Route::post('/{devis}/refuser', [Devis::class, 'refuser'])->whereNumber('devis')->name('refuser');
        Route::post('/{devis}/annuler', [Devis::class, 'annuler'])->whereNumber('devis')->name('annuler');
        Route::post('/{devis}/dupliquer', [Devis::class, 'dupliquer'])->whereNumber('devis')->name('dupliquer');
        Route::post('/{devis}/attribuer', [Devis::class, 'attribuer'])->whereNumber('devis')->name('attribuer');
        Route::post('/{devis}/convertir', [Devis::class, 'convertir'])->whereNumber('devis')->name('convertir');
        Route::get('/{devis}/imprimer', [Devis::class, 'imprimer'])->whereNumber('devis')->name('imprimer');
    });
    Route::middleware('throttle:30,1')->prefix('groupe/pipeline')->name('pipeline025.')->group(function (): void {
        Route::get('/', [PipelineGroupe025Controller::class, 'index'])->name('index');
    });
});
```

### FILE: bootstrap/app.php | MODE: replace
```php
<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Routes complémentaires (023 refacturation interne, 024 mandats, 025 devis, 026 facturation des devis), chargées si présentes.
            foreach (['refacturation023.php', 'mandats024.php', 'devis025.php', 'facturation026.php'] as $fichier) {
                if (is_file(base_path('routes/'.$fichier))) {
                    Route::middleware('web')->group(base_path('routes/'.$fichier));
                }
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
    $middleware->redirectGuestsTo('/connexion');
})
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
```

### FILE: resources/views/devis026/liste.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Devis à facturer')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Devis à facturer</h1>
    <p class="d25-note">Devis acceptés comportant des lignes ponctuelles (installation, matériel, prestation unique). Les lignes récurrentes ne sont pas concernées : elles relèvent du contrat. Un devis ne donne lieu qu’à une facture.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-panel">
        <form method="GET" action="{{ route('factures.devis.index') }}" class="d25-filtres">
            <label>Afficher
                <select name="statut">
                    <option value="a_facturer" @selected($statut === 'a_facturer')>À facturer</option>
                    <option value="facture" @selected($statut === 'facture')>Déjà facturés</option>
                    <option value="" @selected($statut === null)>Tous</option>
                </select></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Devis</th><th>Accepté le</th><th>Destinataire</th><th>Objet</th><th>Ponctuel HT</th><th>TVA</th><th>Facture</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($devis as $d)
                <tr>
                    <td>{{ $d->numero }}</td><td>{{ $d->date_decision }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td><td>{{ $d->objet }}</td>
                    <td>{{ $m($d->ponctuel_ht) }}</td><td>{{ $m($d->ponctuel_tva) }}</td>
                    <td>@if($d->facture_id)<a href="{{ route('factures.show', $d->facture_id) }}">{{ $d->facture_numero }}</a>@else À facturer @endif</td>
                    @if($peutEcrire)<td>@unless($d->facture_id)<a class="d25-bouton" href="{{ route('factures.devis.create', $d->id) }}">Facturer</a>@endunless</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 8 : 7 }}">Aucun devis dans cette liste.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/devis026/facturer.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Facturer le devis '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Facturer le devis {{ $devis->numero }}</h1>
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-panel">
        <dl class="d25-dl">
            <dt>Objet</dt><dd>{{ $devis->objet }}</dd>
            <dt>Destinataire</dt><dd>{{ $devis->client_nom ?? $devis->prospect_nom ?? '—' }}</dd>
            <dt>Accepté</dt><dd>le {{ $devis->date_decision }} par {{ $devis->signataire_client }}@if($devis->reference_bon_commande) — bon de commande {{ $devis->reference_bon_commande }}@endif</dd>
        </dl>
        <h2>Lignes ponctuelles à facturer</h2>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Désignation</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise</th><th>Total HT</th><th>TVA</th></tr></thead>
            <tbody>
            @foreach($ponctuel['lignes'] as $l)
                <tr><td>{{ $l['designation'] }}</td><td>{{ $l['quantite'] }}</td><td>{{ $m($l['prix_unitaire_ht']) }}</td><td>{{ $l['remise_pourcent'] }} %</td><td>{{ $m($l['total_ht']) }}</td><td>{{ $m($l['total_tva']) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot><tr><th colspan="4">Montant de la facture</th><th>{{ $m($ponctuel['ht']) }}</th><th>{{ $m($ponctuel['tva']) }}</th></tr></tfoot>
        </table></div>
        <p class="d25-note">Le montant et la TVA sont repris à l’identique du devis. Les lignes récurrentes ne sont pas facturées ici (contrat).</p>
    </section>
    <form method="POST" action="{{ route('factures.devis.store', $devis->id) }}" class="d25-form">
        @csrf
        <section class="d25-panel d25-grille">
            <label>Numéro de facture<input type="text" name="numero" maxlength="50" value="{{ old('numero') }}" required></label>
            <label>Date de facture<input type="date" name="date_facture" value="{{ old('date_facture', now()->toDateString()) }}" min="{{ $devis->date_decision }}" max="{{ now()->toDateString() }}" required></label>
            <label>Délai de paiement (jours)<input type="number" name="delai_jours" min="0" max="3650" value="{{ old('delai_jours', 30) }}"></label>
            @if($devis->client_id === null)
                <label>Client existant
                    <select name="client_id"><option value="">—</option>
                        @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) old('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                    </select></label>
                @if($peutCreerClient)
                    <label class="d25-case d25-large"><input type="checkbox" name="creer_client" value="1" @checked(old('creer_client'))> Ou créer le client à partir du prospect</label>
                    <label>Code du nouveau client<input type="text" name="client_code" maxlength="20" value="{{ old('client_code') }}"></label>
                    <label>Nom du client<input type="text" name="client_nom" maxlength="200" value="{{ old('client_nom', $prospect?->nom) }}"></label>
                @else
                    <p class="d25-note d25-large">Le devis n’a pas encore de client : choisissez un client existant, ou demandez à la direction de le créer.</p>
                @endif
            @endif
        </section>
        <p><button type="submit" class="d25-bouton">Créer la facture</button> <a href="{{ route('factures.devis.index') }}">Annuler</a></p>
    </form>
</main>
@endsection
```

### FILE: resources/views/devis025/show.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('title', 'Devis '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <div class="d25-entete">
        <h1>Devis {{ $devis->numero }} @if($devis->revision > 1)<small>(révision {{ $devis->revision }})</small>@endif</h1>
        <span class="d25-statut d25-statut-{{ $statutEffectif }}">{{ \App\Models\DevisCommercial025::LIBELLES[$statutEffectif] ?? $statutEffectif }}</span>
    </div>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="d25-panel">
        <dl class="d25-dl">
            <dt>Objet</dt><dd>{{ $devis->objet }}</dd>
            <dt>Destinataire</dt><dd>{{ $devis->client_nom ?? $devis->prospect_nom ?? '—' }}</dd>
            <dt>Commercial</dt><dd>{{ $commercialNom ?? 'Non attribué' }}</dd>
            <dt>Date / validité</dt><dd>{{ $devis->date_devis }} → {{ $devis->date_validite }}</dd>
            @if($devis->date_envoi)<dt>Envoyé le</dt><dd>{{ $devis->date_envoi }}</dd>@endif
            @if($devis->statut === 'accepte')<dt>Accepté</dt><dd>le {{ $devis->date_decision }} par {{ $devis->signataire_client }}@if($devis->reference_bon_commande) — bon de commande {{ $devis->reference_bon_commande }}@endif</dd>@endif
            @if(in_array($devis->statut, ['refuse', 'annule'], true))<dt>{{ $devis->statut === 'refuse' ? 'Refusé' : 'Annulé' }}</dt><dd>le {{ $devis->date_decision }} — {{ $devis->motif_decision }}</dd>@endif
            @if($opportunite)<dt>Opportunité</dt><dd><a href="{{ route('commercial.opportunites.show', $opportunite->id) }}">{{ $opportunite->titre }}</a> ({{ $opportunite->etape }})</dd>@endif
            @if($parent)<dt>Révision de</dt><dd><a href="{{ route('commercial.devis.show', $parent->id) }}">{{ $parent->numero }}</a></dd>@endif
            @if($contrat)<dt>Contrat</dt><dd><a href="{{ route('contrats.show', $contrat->id) }}">{{ $contrat->reference }}</a> ({{ $contrat->statut }})</dd>@endif
        </dl>
    </section>

    <section class="d25-panel">
        <h2>Lignes</h2>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Désignation</th><th>Fréquence</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise</th><th>TVA</th><th>Total HT</th></tr></thead>
            <tbody>
            @foreach($lignes as $l)
                <tr><td>{{ $l['ordre'] }}</td><td>{{ $l['designation'] }}</td><td>{{ $l['frequence'] }}</td><td>{{ $l['quantite'] }}</td>
                    <td>{{ $m($l['prix_unitaire_ht']) }}</td><td>{{ $l['remise_pourcent'] }} %</td>
                    <td>{{ rtrim(rtrim(number_format((float) $l['tva_taux'] * 100, 2, '.', ''), '0'), '.') }} %</td><td>{{ $m($l['total_ht']) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot>
                <tr><th colspan="7">Total HT</th><th>{{ $m($devis->total_ht) }}</th></tr>
                <tr><th colspan="7">TVA</th><th>{{ $m($devis->total_tva) }}</th></tr>
                <tr><th colspan="7">Total TTC</th><th>{{ $m($devis->total_ttc) }}</th></tr>
            </tfoot>
        </table></div>
        @if($devis->conditions)<h3>Conditions</h3><p class="d25-pre">{{ $devis->conditions }}</p>@endif
    </section>

    @if($devis->statut === 'accepte' && \Brick\Math\BigDecimal::of($facturation['ponctuel']['ht'])->isGreaterThan(0))
    <section class="d25-panel">
        <h2>Facturation des lignes ponctuelles</h2>
        @if($facturation['facture'])
            <p>Facturé : <a href="{{ route('factures.show', $facturation['facture']->id) }}">facture {{ $facturation['facture']->numero }}</a> du {{ $facturation['facture']->date_facture }} — {{ $m($facturation['facture']->montant_ht) }} HT.</p>
        @else
            <p>À facturer : <strong>{{ $m($facturation['ponctuel']['ht']) }} HT</strong> (TVA {{ $m($facturation['ponctuel']['tva']) }}).
            @if($peutFacturer)<a class="d25-bouton" href="{{ route('factures.devis.create', $devis->id) }}">Créer la facture</a>@else Transmettre à la comptabilité pour facturation.@endif</p>
        @endif
    </section>
    @endif

    <section class="d25-panel">
        <h2>Actions</h2>
        <p class="d25-actions"><a class="d25-bouton" href="{{ route('commercial.devis.imprimer', $devis->id) }}" target="_blank" rel="noopener">Imprimer / PDF</a>
        @if($peutEcrire && $devis->statut === 'brouillon')
            <a class="d25-bouton" href="{{ route('commercial.devis.edit', $devis->id) }}">Modifier</a>
        @endif</p>

        @if($peutEcrire)
        @if($devis->statut === 'brouillon')
            <form method="POST" action="{{ route('commercial.devis.envoyer', $devis->id) }}" class="d25-inline">@csrf<button type="submit">Marquer comme envoyé au client</button></form>
        @endif

        @if($devis->statut === 'envoye')
            <form method="POST" action="{{ route('commercial.devis.accepter', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Enregistrer l’acceptation (signature)</h3>
                <label>Date d’acceptation<input type="date" name="date_decision" value="{{ old('date_decision', now()->toDateString()) }}" required></label>
                <label>Signataire côté client<input type="text" name="signataire_client" maxlength="150" value="{{ old('signataire_client') }}" required></label>
                <label>Bon de commande (facultatif)<input type="text" name="reference_bon_commande" maxlength="60" value="{{ old('reference_bon_commande') }}"></label>
                <button type="submit">Accepter le devis</button>
            </form>
            <form method="POST" action="{{ route('commercial.devis.refuser', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Enregistrer un refus</h3>
                <label>Motif<input type="text" name="motif" minlength="5" maxlength="200" required></label>
                @if($opportunite)<label class="d25-case"><input type="checkbox" name="opportunite_perdue" value="1"> Marquer aussi l’opportunité comme perdue</label>@endif
                <button type="submit">Refuser</button>
            </form>
        @endif

        @if(in_array($devis->statut, ['brouillon', 'envoye'], true))
            <form method="POST" action="{{ route('commercial.devis.annuler', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Annuler le devis</h3>
                <label>Motif<input type="text" name="motif" minlength="5" maxlength="200" required></label>
                <button type="submit">Annuler</button>
            </form>
        @endif

        <form method="POST" action="{{ route('commercial.devis.dupliquer', $devis->id) }}" class="d25-inline">@csrf
            <button type="submit">Créer une révision (copie en brouillon)</button></form>

        <form method="POST" action="{{ route('commercial.devis.attribuer', $devis->id) }}" class="d25-bloc">@csrf
            <h3>Commercial en charge</h3>
            <label>Commercial
                <select name="commercial_id"><option value="">Non attribué</option>
                    @foreach($commerciaux as $c)<option value="{{ $c->id }}" @selected((int) $devis->commercial_id === (int) $c->id)>{{ $c->nom }}</option>@endforeach
                </select></label>
            <button type="submit">Enregistrer</button>
        </form>

        @if($devis->statut === 'accepte' && $devis->contrat_id === null)
            @if(! $recurrent)
                <p class="d25-note">Ce devis ne contient que des lignes ponctuelles : il n’y a pas de contrat à créer. Facturez directement ({{ $m($ponctuel) }} HT).</p>
            @elseif($peutConvertir)
            <form method="POST" action="{{ route('commercial.devis.convertir', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Convertir en contrat</h3>
                <label>Périodicité de facturation
                    <select name="periodicite">
                        @foreach($apercu as $p => $montant)<option value="{{ $p }}" @selected(old('periodicite', $periodiciteSuggeree) === $p)>{{ $p }} — {{ $m($montant) }} HT par période</option>@endforeach
                    </select></label>
                <label>Début du contrat<input type="date" name="date_debut" value="{{ old('date_debut', now()->toDateString()) }}" required></label>
                <label>Fin (facultatif)<input type="date" name="date_fin" value="{{ old('date_fin') }}"></label>
                <label>Référence du contrat<input type="text" name="reference" maxlength="60" value="{{ old('reference', 'CTR-'.substr($devis->numero, 4)) }}"></label>
                @if($devis->client_id === null)
                    <label>Client existant
                        <select name="client_id"><option value="">—</option>
                            @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) old('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                        </select></label>
                    @if($peutCreerClient)
                        <label class="d25-case"><input type="checkbox" name="creer_client" value="1" @checked(old('creer_client'))> Ou créer le client à partir du prospect</label>
                        <label>Code du nouveau client<input type="text" name="client_code" maxlength="20" value="{{ old('client_code') }}"></label>
                        <label>Nom du client<input type="text" name="client_nom" maxlength="200" value="{{ old('client_nom', $prospect?->nom) }}"></label>
                    @else
                        <p class="d25-note">La création d’un client est réservée à la direction : choisissez un client existant ou demandez sa création.</p>
                    @endif
                @endif
                @if(\Brick\Math\BigDecimal::of($ponctuel)->isGreaterThan(0))<p class="d25-note">Les lignes ponctuelles ({{ $m($ponctuel) }} HT) ne sont pas incluses dans le contrat ; elles seront mentionnées dans ses notes.</p>@endif
                <button type="submit">Créer le contrat (brouillon)</button>
            </form>
            @else
                <p class="d25-note">La conversion en contrat requiert les droits d’écriture sur le module Contrats ; demandez à la direction de la société.</p>
            @endif
        @endif
        @endif
    </section>
</main>
@endsection
```

### FILE: resources/views/devis025/index.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('title', 'Devis commerciaux')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
<main class="d25-page">
    <div class="d25-entete">
        <h1>Devis commerciaux</h1>
        @if($peutEcrire)<a class="d25-bouton" href="{{ route('commercial.devis.create') }}">Nouveau devis</a>@endif
    </div>
    <p class="d25-note">Cycle de vente : brouillon → envoyé → accepté (signature) → contrat. Les devis historiques de la V2 restent consultables dans le module Commercial.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="d25-kpis" aria-label="Indicateurs {{ $annee }}">
        <div><span>Devis émis {{ $annee }}</span><strong>{{ $synthese['envoyes'] }}</strong></div>
        <div><span>En cours</span><strong>{{ $synthese['en_cours'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['montant_en_cours']) }} HT</small></div>
        <div><span>À relancer (validité ≤ 7 j)</span><strong>{{ $synthese['a_relancer'] }}</strong></div>
        <div><span>Acceptés</span><strong>{{ $synthese['acceptes'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['montant_signe']) }} HT</small></div>
        <div><span>Taux de transformation</span><strong>{{ $synthese['taux'] === null ? '—' : $synthese['taux'].' %' }}</strong><small>acceptés / (acceptés + refusés + expirés)</small></div>
        <div><span>Récurrent signé</span><strong>{{ \App\Support\Montant::afficher($synthese['recurrent_mensuel_signe']) }}</strong><small>par mois, HT</small></div>
        <div><span>Ponctuel à facturer</span><strong>{{ $synthese['a_facturer'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['a_facturer_ht']) }} HT</small></div>
    </section>

    <section class="d25-panel">
        <form method="GET" action="{{ route('commercial.devis.index') }}" class="d25-filtres">
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ request()->has('annee') ? request('annee') : $annee }}" placeholder="Toutes"></label>
            <label>Statut
                <select name="statut"><option value="">Tous</option>
                    @foreach($statuts as $s)<option value="{{ $s }}" @selected(($filtres['statut'] ?? '') === $s)>{{ \App\Models\DevisCommercial025::LIBELLES[$s] ?? ucfirst($s) }}</option>@endforeach
                </select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Numéro ou objet"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Numéro</th><th>Date</th><th>Destinataire</th><th>Objet</th><th>Total HT</th><th>Validité</th><th>Statut</th></tr></thead>
            <tbody>
            @forelse($devis as $d)
                <tr>
                    <td><a href="{{ route('commercial.devis.show', $d->id) }}">{{ $d->numero }}</a>@if($d->revision > 1) <small>(rév. {{ $d->revision }})</small>@endif</td>
                    <td>{{ $d->date_devis }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td>
                    <td>{{ $d->objet }}</td>
                    <td>{{ \App\Support\Montant::afficher($d->total_ht) }}</td>
                    <td>{{ $d->date_validite }}</td>
                    <td><span class="d25-statut d25-statut-{{ $d->statutEffectif() }}">{{ \App\Models\DevisCommercial025::LIBELLES[$d->statutEffectif()] ?? $d->statutEffectif() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="7">Aucun devis pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/devis025/groupe.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('title', 'Pipeline commercial du groupe')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Pipeline commercial du groupe</h1>
    <p class="d25-note">Devis commerciaux natifs de chaque société, pour l’année choisie. Chaque société vend à ses propres clients : ces chiffres ne contiennent aucune refacturation interne. Le taux de transformation est calculé sur les devis décidés (acceptés, refusés ou expirés).</p>
    <section class="d25-panel">
        <form method="GET" action="{{ route('pipeline025.index') }}" class="d25-filtres">
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ $annee }}" required></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Société</th><th>Émis</th><th>En cours</th><th>Montant en cours HT</th><th>Acceptés</th><th>Refusés</th><th>Expirés</th><th>Taux</th><th>Signé HT</th><th>Récurrent / mois</th><th>Ponctuel à facturer HT</th></tr></thead>
            <tbody>
            @forelse($synthese['lignes'] as $l)
                <tr><td>{{ $l['nom'] }} ({{ $l['code'] }})</td><td>{{ $l['envoyes'] }}</td><td>{{ $l['en_cours'] }}</td><td>{{ $m($l['montant_en_cours']) }}</td>
                    <td>{{ $l['acceptes'] }}</td><td>{{ $l['refuses'] }}</td><td>{{ $l['expires'] }}</td>
                    <td>{{ $l['taux'] === null ? '—' : $l['taux'].' %' }}</td><td>{{ $m($l['montant_signe']) }}</td><td>{{ $m($l['recurrent_mensuel_signe']) }}</td><td>{{ $m($l['a_facturer_ht']) }}</td></tr>
            @empty
                <tr><td colspan="11">Aucune société.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th>Groupe</th><th>{{ $synthese['total']['envoyes'] }}</th><th>{{ $synthese['total']['en_cours'] }}</th><th>{{ $m($synthese['total']['montant_en_cours']) }}</th>
                <th>{{ $synthese['total']['acceptes'] }}</th><th>{{ $synthese['total']['refuses'] }}</th><th>{{ $synthese['total']['expires'] }}</th>
                <th>{{ $synthese['total']['taux'] === null ? '—' : $synthese['total']['taux'].' %' }}</th><th>{{ $m($synthese['total']['montant_signe']) }}</th><th>{{ $m($synthese['total']['recurrent_mensuel_signe']) }}</th><th>{{ $m($synthese['total']['a_facturer_ht']) }}</th></tr></tfoot>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: apply_edits_026.php | MODE: create
```php
<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 026.
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées dans un même fichier. Sauvegarde dans .fortitude_backups/edits026_<horodatage>/.
 * À lancer après « php apply_patch.php ».
 */
// Intégration des devis natifs au calcul de performance 021K (service) et à sa page (vue).
$edits = [
    ['app/Services/PerformanceCommerciale021K.php', 'natifs_acceptes', "'taux_devis'=>null,",
        "'taux_devis'=>null,'natifs_acceptes'=>0,'natifs_ht'=>'0.00','natifs_recurrent'=>'0.00',"],
    ['app/Services/PerformanceCommerciale021K.php', 'PerformanceDevisNatifs026::integrer', "\$goals=DB::table('objectifs_commerciaux_021k')",
        "\\App\\Support\\PerformanceDevisNatifs026::integrer(\$societe,\$debut,\$fin,\$agence,\$lignes,\$nonAttribues);\n        \$goals=DB::table('objectifs_commerciaux_021k')"],
    ['app/Services/PerformanceCommerciale021K.php', 'I::somme($r->proformas_ht,$r->natifs_ht),$r->objectif_ht', "\$r->taux_objectif=I::pourcentage(\$r->proformas_ht,\$r->objectif_ht);",
        "\$r->taux_objectif=I::pourcentage(I::somme(\$r->proformas_ht,\$r->natifs_ht),\$r->objectif_ht);"],
    ['app/Services/PerformanceCommerciale021K.php', 'I::somme($total,I::somme($r->proformas_ht,$r->natifs_ht))', "\$total=I::somme(\$total,\$r->proformas_ht);",
        "\$total=I::somme(\$total,I::somme(\$r->proformas_ht,\$r->natifs_ht));"],
    ['app/Services/PerformanceCommerciale021K.php', 'PerformanceDevisNatifs026::fusionnerMensuels', "\$months=[];",
        "\$mensuels=\\App\\Support\\PerformanceDevisNatifs026::fusionnerMensuels(\$mensuels,\$societe,\$debut,\$fin,\$agence);\n        \$months=[];"],
    ['app/Services/PilotageDirection021L.php', '(float)$b->natifs_ht', "usort(\$commerciaux,static fn(object \$a,object \$b): int => (float)\$b->proformas_ht <=> (float)\$a->proformas_ht);",
        "usort(\$commerciaux,static fn(object \$a,object \$b): int => (float)\$b->proformas_ht + (float)\$b->natifs_ht <=> (float)\$a->proformas_ht + (float)\$a->natifs_ht);"],
    ['resources/views/direction021l/index.blade.php', '(float)$c->natifs_ht', "<th>{{ \$c->nom }}</th><td>{{ number_format((float)\$c->proformas_ht,0,',',' ') }} Ar</td>",
        "<th>{{ \$c->nom }}</th><td>{{ number_format((float)\$c->proformas_ht + (float)\$c->natifs_ht,0,',',' ') }} Ar</td>"],
    ['resources/views/commercial021k/index.blade.php', 'Proformas validées et devis natifs acceptés', "<small>Proformas validées sur la période</small>",
        "<small>Proformas validées et devis natifs acceptés sur la période</small>"],
    ['resources/views/commercial021k/index.blade.php', 'dont devis natifs', "<th>Proformas validées</th><th>Production HT</th>",
        "<th>Proformas + devis natifs acceptés</th><th>Production HT</th><th>dont devis natifs</th><th>Récurrent mensuel natif</th>"],
    ['resources/views/commercial021k/index.blade.php', '$r->proformas + $r->natifs_acceptes', "<td>{{ \$r->proformas }}</td><td>{{ number_format((float)\$r->proformas_ht,0,',',' ') }}</td>",
        "<td>{{ \$r->proformas + \$r->natifs_acceptes }}</td><td>{{ number_format((float)\$r->proformas_ht + (float)\$r->natifs_ht,0,',',' ') }}</td><td>{{ number_format((float)\$r->natifs_ht,0,',',' ') }}</td><td>{{ number_format((float)\$r->natifs_recurrent,0,',',' ') }}</td>"],
    ['resources/views/commercial021k/index.blade.php', '<tr><td colspan="11">Aucun commercial', "<tr><td colspan=\"9\">Aucun commercial enregistré pour cette société.</td></tr>@endforelse\n        </tbody></table></div>\n    </section>",
        "<tr><td colspan=\"11\">Aucun commercial enregistré pour cette société.</td></tr>@endforelse\n        </tbody></table></div>\n    </section>"],
    ['resources/views/commercial021k/index.blade.php', 'Devis natifs :', "<p><strong>Devis validés :</strong>",
        "<p><strong>Devis natifs :</strong> les devis commerciaux de Fortitude sont comptés dans les devis datés (émis, acceptés, refusés) et leur montant accepté entre dans la production à la date d’acceptation, comme une proforma validée. Un devis sans commercial attribué figure parmi les documents non attribués.</p>\n        <p><strong>Devis validés :</strong>"],
];

$racine = __DIR__;
$plan = [];
$erreurs = [];
foreach (array_map(static fn (array $e): array => $e + [4 => false], $edits) as [$rel, $marqueur, $cherche, $remplace, $optionnel]) {
    $chemin = $racine.'/'.$rel;
    if (! is_file($chemin)) {
        if ($optionnel) { echo "Ignoré (fichier absent) : $rel\n"; continue; }
        $erreurs[] = "Fichier introuvable : $rel"; continue;
    }
    $contenu = $plan[$rel]['contenu'] ?? (string) file_get_contents($chemin);
    $plan[$rel]['origine'] ??= (string) file_get_contents($chemin);
    if (str_contains($contenu, $marqueur)) {
        echo "Déjà appliqué : $rel (".substr($marqueur, 0, 40).")\n";
        $plan[$rel]['contenu'] = $contenu;
        continue;
    }
    // Ancre tolérante aux fins de ligne mélangées (LF et CRLF dans un même fichier).
    $motif = '/'.implode('\r?\n', array_map(static fn (string $l): string => preg_quote($l, '/'), explode("\n", $cherche))).'/';
    $nb = preg_match_all($motif, $contenu, $trouve, PREG_OFFSET_CAPTURE);
    if ($nb !== 1) { $erreurs[] = "Ancre introuvable ou ambiguë ($nb occurrence(s)) dans $rel : ".substr($cherche, 0, 60); continue; }
    [$texte, $debut] = $trouve[0][0];
    $fin = $debut + strlen($texte);
    $eol = (str_contains($texte, "\r\n") || substr($contenu, $fin, 2) === "\r\n") ? "\r\n" : "\n";
    $nouveau = str_replace("\n", $eol, str_replace("\r\n", "\n", $remplace));
    $plan[$rel]['contenu'] = substr($contenu, 0, $debut).$nouveau.substr($contenu, $fin);
    echo "À modifier : $rel\n";
}
if ($erreurs !== []) {
    fwrite(STDERR, "ABANDON, aucun fichier modifié :\n- ".implode("\n- ", $erreurs)."\n");
    exit(1);
}
$dir = $racine.'/.fortitude_backups/edits026_'.date('Ymd_His');
$ecrits = 0;
foreach ($plan as $rel => $p) {
    if (($p['contenu'] ?? $p['origine']) === $p['origine']) { continue; }
    $dest = $dir.'/'.$rel;
    if (! is_dir(dirname($dest)) && ! mkdir(dirname($dest), 0775, true) && ! is_dir(dirname($dest))) { fwrite(STDERR, "Sauvegarde impossible : $rel\n"); exit(1); }
    copy($racine.'/'.$rel, $dest);
    file_put_contents($racine.'/'.$rel, $p['contenu']);
    $ecrits++;
}
echo $ecrits === 0 ? "Rien à faire : toutes les modifications sont déjà en place.\n" : "$ecrits fichier(s) modifié(s). Sauvegarde : $dir\n";
```

### FILE: apply_nav_026.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute au menu Facturation le lien « Devis à facturer ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'factures.devis.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('factures.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'facturation') && \\App\\Support\\AccesComptable::voir(auth()->user())) <a href=\"{{ route('factures.devis.index') }}\" @if(request()->routeIs('factures.devis.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Devis à facturer</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav026_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Concerns/FixturesCommercial026.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\DevisCommercial025;
use App\Models\User;
use App\Services\DevisCommerciaux025;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Fixtures communes des suites 026 : trois sociétés temporaires, comptes par rôle, devis acceptés. */
trait FixturesCommercial026
{
    private int $a;
    private int $b;
    private int $p;
    private User $admin;
    private User $direction;
    private User $commercial;
    private User $comptable;
    private User $lecteurGroupe;
    private User $directionB;
    private DevisCommerciaux025 $svc;

    protected function preparerBase(string $suite): void
    {
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307
            || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite '.$suite.' exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'prospects', 'opportunites', 'clients', 'contrats_clients', 'factures',
            'devis_commerciaux_025', 'lignes_devis_commerciaux_025', 'facturations_devis_026', 'commerciaux', 'proformas', 'devis', 'agences'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T026'.$i, 'nom' => 'Société de test 026 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour '.$suite.'.');
        }
        [$this->a, $this->b, $this->p] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->direction = $this->membre('direction', $this->a);
        $this->commercial = $this->membre('commercial', $this->a);
        $this->comptable = $this->membre('comptable', $this->a);
        $this->directionB = $this->membre('direction', $this->b);
        $this->svc = app(DevisCommerciaux025::class);
    }

    protected function terminerBase(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
    }

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 026', 'email' => 'test026'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest026!', PASSWORD_BCRYPT, ['cost' => 4]),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function membre(string $role, int $societe, ?int $appartenance = null): User
    {
        $u = $this->utilisateur('aucun', $appartenance);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function connecter(User $u, int $societe): void
    {
        $this->actingAs($u);
        session()->put('societe_active_id', $societe);
    }

    private function http(User $u, int $societe): static
    {
        return $this->actingAs($u)->withSession(['societe_active_id' => $societe, 'fortitude_mfa_user_id' => $u->id]);
    }

    private function client(int $societe, string $code = 'CLI1', string $nom = 'Client de test', ?int $agence = null): int
    {
        return (int) DB::table('clients')->insertGetId(['societe_id' => $societe, 'code' => $code, 'nom' => $nom, 'agence_id' => $agence]);
    }

    private function prospect(int $societe, string $nom = 'Prospect de test', ?int $clientId = null): int
    {
        return (int) DB::table('prospects')->insertGetId(['societe_id' => $societe, 'nom' => $nom,
            'telephone' => '0340000000', 'email' => 'p@example.invalid', 'client_id' => $clientId]);
    }

    private function donnees(array $sur = []): array
    {
        return $sur + ['objet' => 'Installation et télésurveillance', 'prospect_id' => null, 'client_id' => null,
            'date_devis' => now()->toDateString(), 'date_validite' => now()->addDays(30)->toDateString(),
            'conditions' => 'Paiement à 30 jours.'];
    }

    private function ligne(string $designation, string $frequence, string $qte, string $prix, string $remise = '0', string $tva = '0.2000'): array
    {
        return ['designation' => $designation, 'frequence' => $frequence, 'quantite' => $qte,
            'prix_unitaire_ht' => $prix, 'remise_pourcent' => $remise, 'tva_taux' => $tva];
    }

    /** Ponctuel : 180 000 + 50 000 HT (TVA 36 000 + 0) ; récurrent : 30 000 par mois. */
    private function lignesMixtes(): array
    {
        return [$this->ligne('Installation', 'ponctuel', '2', '100000.00', '10'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00'),
            $this->ligne('Câblage', 'ponctuel', '1', '50000.00', '0', '0')];
    }

    /** Devis créé par l'acteur, envoyé puis accepté aujourd'hui. */
    private function devisAccepte(User $acteur, int $societe, array $donnees, array $lignes): DevisCommercial025
    {
        $this->connecter($acteur, $societe);
        $d = $this->svc->creer($acteur, $donnees, $lignes);
        $this->svc->envoyer($acteur, (int) $d->id);
        $this->svc->accepter($acteur, (int) $d->id, ['date_decision' => now()->toDateString(),
            'signataire_client' => 'M. Rakoto', 'reference_bon_commande' => 'BC-26']);
        return DevisCommercial025::query()->findOrFail($d->id);
    }

    private function refus(callable $action, string $cle, string $contexte = ''): void
    {
        try {
            $action();
            self::fail('Refus attendu : '.$contexte);
        } catch (ValidationException $e) {
            self::assertArrayHasKey($cle, $e->errors(), $contexte.' — erreurs : '.json_encode(array_keys($e->errors())));
        }
    }
}
```

### FILE: tests/Unit/PerformanceDevisNatifs026UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class PerformanceDevisNatifs026UnitTest extends TestCase
{
    public function test_vues_de_facturation_compilent_et_sans_sortie_non_echappee(): void
    {
        $fichiers = glob(dirname(__DIR__, 2).'/resources/views/devis026/*.blade.php');
        self::assertCount(2, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_integration_021k_est_en_place_dans_le_service_et_la_vue(): void
    {
        $racine = dirname(__DIR__, 2);
        $service = (string) file_get_contents($racine.'/app/Services/PerformanceCommerciale021K.php');
        foreach (['PerformanceDevisNatifs026::integrer', 'PerformanceDevisNatifs026::fusionnerMensuels',
            'I::somme($r->proformas_ht,$r->natifs_ht),$r->objectif_ht', 'I::somme($total,I::somme($r->proformas_ht,$r->natifs_ht))'] as $marqueur) {
            self::assertStringContainsString($marqueur, $service, $marqueur);
        }
        $vue = (string) file_get_contents($racine.'/resources/views/commercial021k/index.blade.php');
        foreach (['dont devis natifs', 'Récurrent mensuel natif', 'Devis natifs :'] as $marqueur) {
            self::assertStringContainsString($marqueur, $vue, $marqueur);
        }
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_026.php');
        self::assertStringContainsString("str_contains(\$contenu, 'factures.devis.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_026.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
        self::assertStringContainsString('edits026_', $edits);
    }
}
```

### FILE: tests/Feature/FacturationDevis026FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Models\Client;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Services\FacturationDevis026;
use App\Services\MandatsService024;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class FacturationDevis026FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private FacturationDevis026 $fact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('026');
        $this->fact = app(FacturationDevis026::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function saisie(array $sur = []): array
    {
        return $sur + ['numero' => 'FA-26-0001', 'date_facture' => now()->toDateString(), 'delai_jours' => 30];
    }

    private function devisMixte(?int $client = null): DevisCommercial025
    {
        $client ??= $this->client($this->a, 'C'.bin2hex(random_bytes(5)), 'Hôtel Soleil');
        return $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
    }

    // ---------------------------------------------------------------- facturation

    public function test_la_facture_reprend_exactement_les_lignes_ponctuelles_du_devis(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $d = $this->devisMixte($client);
        $ponctuel = $this->fact->ponctuel((int) $d->id);
        self::assertSame(['230000.00', '36000.00'], [$ponctuel['ht'], $ponctuel['tva']]);
        self::assertSame(1, $this->fact->requete('a_facturer')->count());

        $this->connecter($this->comptable, $this->a);
        $facture = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $f = Facture::query()->findOrFail($facture->id);
        self::assertSame(['FA-26-0001', now()->toDateString(), $client, '230000.00', '36000.00', 30, 'facture'],
            [$f->numero, $f->date_facture, (int) $f->client_id, $f->montant_ht, $f->tva, (int) $f->delai_jours, $f->origine]);
        self::assertStringStartsWith('Devis '.$d->numero, (string) $f->type_service);
        foreach (['Installation', 'Câblage', 'BC-26', $d->numero] as $attendu) {
            self::assertStringContainsString($attendu, (string) $f->observations);
        }
        self::assertStringNotContainsString('Télésurveillance', (string) $f->observations, 'les lignes récurrentes ne sont pas facturées');

        $lien = DB::table('facturations_devis_026')->where('devis_id', $d->id)->first();
        self::assertSame([(int) $f->id, '230000.00', '36000.00', $this->a], [(int) $lien->facture_id, $lien->montant_ht, $lien->montant_tva, (int) $lien->societe_id]);
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'facturations_devis_026')->where('row_id', $d->id)->where('action', 'create')->count());
        self::assertSame(1, DB::table('audit_log')->where('table_name', 'factures')->where('row_id', $f->id)->where('action', 'create')->count(), 'journal comptable habituel');
        self::assertSame(0, $this->fact->requete('a_facturer')->count());
        self::assertSame(1, $this->fact->requete('facture')->count());
        self::assertSame('FA-26-0001', $this->fact->factureDe((int) $d->id)->numero);
        self::assertSame($this->a, (int) $f->societe_id);
    }

    public function test_refus_de_facturation_dans_les_cas_incoherents(): void
    {
        $client = $this->client($this->a);
        $d = $this->devisMixte($client);
        $this->connecter($this->comptable, $this->a);
        $f = fn (array $sur, ?int $id = null) => fn () => $this->fact->facturer($this->comptable, $id ?? (int) $d->id, $this->saisie($sur));

        $this->refus($f(['numero' => '']), 'numero', 'numéro vide');
        $this->refus($f(['numero' => str_repeat('X', 51)]), 'numero', 'numéro trop long');
        $this->refus($f(['date_facture' => '2026-02-31']), 'date_facture', 'date invalide');
        $this->refus($f(['date_facture' => now()->addDay()->toDateString()]), 'date_facture', 'date future');
        $this->refus($f(['date_facture' => now()->subDay()->toDateString()]), 'date_facture', 'avant l’acceptation');
        $this->refus($f(['delai_jours' => 4000]), 'delai_jours', 'délai hors bornes');
        self::assertSame(0, Facture::query()->count(), 'aucune facture après les refus');

        $this->connecter($this->commercial, $this->a);
        $envoye = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
        $this->connecter($this->comptable, $this->a);
        $this->refus($f([], (int) $envoye->id), 'devis', 'devis non accepté');

        $recurrent = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);
        $this->connecter($this->comptable, $this->a);
        $this->refus($f([], (int) $recurrent->id), 'devis', 'aucune ligne ponctuelle');
        $offert = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]),
            [$this->ligne('Geste commercial', 'ponctuel', '1', '5000.00', '100'), $this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);
        $this->connecter($this->comptable, $this->a);
        $this->refus($f([], (int) $offert->id), 'devis', 'ponctuel entièrement remisé');

        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $this->refus($f(['numero' => 'FA-26-0002']), 'devis', 'double facturation');
        $d2 = $this->devisMixte($client);
        $this->connecter($this->comptable, $this->a);
        $this->refus($f(['numero' => 'FA-26-0001'], (int) $d2->id), 'numero', 'numéro déjà utilisé');
        self::assertSame(1, Facture::query()->count());
        self::assertSame(1, DB::table('facturations_devis_026')->count());
    }

    public function test_seule_la_comptabilite_facture(): void
    {
        $d = $this->devisMixte();
        foreach ([$this->commercial, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->fact->facturer($interdit, (int) $d->id, $this->saisie());
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame(0, Facture::query()->count());
        $this->connecter($this->direction, $this->a);
        self::assertSame('FA-26-0001', $this->fact->facturer($this->direction, (int) $d->id, $this->saisie())->numero);
        // Un acteur ne peut agir qu'au nom de l'utilisateur authentifié.
        $d2 = $this->devisMixte();
        $this->connecter($this->commercial, $this->a);
        try {
            $this->fact->facturer($this->comptable, (int) $d2->id, $this->saisie(['numero' => 'FA-26-0009']));
            self::fail('403 attendu');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function test_client_manquant_choix_existant_ou_creation_reservee_a_la_direction(): void
    {
        $existant = $this->client($this->a, 'CLI1', 'Client existant');
        $prospect = $this->prospect($this->a, 'Nouveau client SARL');
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect]), [$this->ligne('Matériel', 'ponctuel', '1', '10000.00')]);
        $this->connecter($this->comptable, $this->a);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'client_id', 'ni client ni création');
        try {
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['creer_client' => true, 'client_code' => 'NVX1']));
            self::fail('403 attendu : seule la direction crée un client');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        self::assertSame(0, Client::query()->where('code', 'NVX1')->count());

        $this->connecter($this->direction, $this->a);
        $this->refus(fn () => $this->fact->facturer($this->direction, (int) $d->id, $this->saisie(['creer_client' => true, 'client_code' => 'CLI1'])), 'client_code', 'code déjà pris');
        $facture = $this->fact->facturer($this->direction, (int) $d->id, $this->saisie(['creer_client' => true, 'client_code' => 'NVX1']));
        $nouveau = Client::query()->where('code', 'NVX1')->firstOrFail();
        self::assertSame([(int) $nouveau->id, 'Nouveau client SARL'], [(int) $facture->client_id, $nouveau->nom]);
        self::assertSame((int) $nouveau->id, (int) $d->fresh()->client_id);
        self::assertSame((int) $nouveau->id, (int) DB::table('prospects')->where('id', $prospect)->value('client_id'));

        $prospect2 = $this->prospect($this->a, 'Autre prospect');
        $d2 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospect2]), [$this->ligne('Matériel', 'ponctuel', '1', '20000.00')]);
        $this->connecter($this->comptable, $this->a);
        $f2 = $this->fact->facturer($this->comptable, (int) $d2->id, $this->saisie(['numero' => 'FA-26-0002', 'client_id' => $existant]));
        self::assertSame($existant, (int) $f2->client_id);
    }

    public function test_les_restrictions_par_module_022_sappliquent_a_la_facturation(): void
    {
        $d = $this->devisMixte();
        DB::table('restrictions_roles_modules_022')->insert(['societe_id' => $this->a, 'role' => 'comptable', 'module' => 'facturation',
            'restriction' => 'lecture', 'created_at' => now(), 'updated_at' => now()]);
        $this->connecter($this->comptable, $this->a);
        try {
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
            self::fail('403 attendu : module facturation en lecture seule pour ce rôle');
        } catch (HttpException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
        $this->http($this->comptable, $this->a)->get('/facturation/devis')->assertOk();
        $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, $this->saisie())->assertForbidden();
        self::assertSame(0, Facture::query()->count());
    }

    public function test_contrat_et_facture_se_partagent_le_devis_sans_chevauchement(): void
    {
        $client = $this->client($this->a);
        $d = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
        $this->connecter($this->commercial, $this->a);
        $contrat = $this->svc->convertir($this->commercial, (int) $d->id, ['periodicite' => 'mensuel', 'date_debut' => now()->toDateString()]);
        $this->connecter($this->comptable, $this->a);
        $facture = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $recurrentHt = '30000.00';
        self::assertSame($recurrentHt, ContratClient::query()->findOrFail($contrat->id)->montant_ht_previsionnel);
        self::assertSame($d->fresh()->total_ht, (string) \Brick\Math\BigDecimal::of(Facture::query()->findOrFail($facture->id)->montant_ht)->plus($recurrentHt)->toScale(2),
            'facture (ponctuel) + une période mensuelle (récurrent) = total HT du devis');
    }

    public function test_isolation_stricte_entre_societes(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->directionB, $this->b);
        self::assertSame(0, $this->fact->requete(null)->count());
        self::assertSame(['lignes' => [], 'ht' => '0.00', 'tva' => '0.00'], $this->fact->ponctuel((int) $d->id));
        $this->expectException(ModelNotFoundException::class);
        $this->fact->facturer($this->directionB, (int) $d->id, $this->saisie());
    }

    public function test_indicateur_a_facturer_par_societe_et_pour_le_groupe(): void
    {
        $client = $this->client($this->a);
        $clientB = $this->client($this->b, 'CLB1');
        $annee = ['date_devis' => '2097-03-01', 'date_validite' => '2097-12-31'];
        $dA = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client] + $annee), $this->lignesMixtes());
        $commercialB = $this->membre('commercial', $this->b);
        $this->devisAccepte($commercialB, $this->b, $this->donnees(['client_id' => $clientB] + $annee), [$this->ligne('Matériel', 'ponctuel', '1', '70000.00', '0', '0')]);
        $this->devisAccepte($commercialB, $this->b, $this->donnees(['client_id' => $clientB] + $annee), [$this->ligne('Abonnement', 'mensuel', '1', '10000.00')]);

        $g = $this->svc->syntheseGroupe(2097);
        self::assertSame([2, '300000.00'], [$g['total']['a_facturer'], $g['total']['a_facturer_ht']], 'les devis sans ligne ponctuelle ne comptent pas');
        $this->connecter($this->comptable, $this->a);
        $this->fact->facturer($this->comptable, (int) $dA->id, $this->saisie());
        $g = $this->svc->syntheseGroupe(2097);
        self::assertSame([1, '70000.00'], [$g['total']['a_facturer'], $g['total']['a_facturer_ht']]);
        $this->connecter($this->commercial, $this->a);
        self::assertSame([0, '0.00'], [$this->svc->synthese(2097)['a_facturer'], $this->svc->synthese(2097)['a_facturer_ht']]);
    }

    public function test_contraintes_sql_du_lien_de_facturation(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $d2 = $this->devisMixte();
        $base = ['societe_id' => $this->a, 'devis_id' => $d2->id, 'facture_id' => $f->id, 'montant_ht' => '1.00', 'montant_tva' => '0.00'];
        foreach (['facture déjà liée à un autre devis' => $base,
            'devis déjà facturé' => array_merge($base, ['devis_id' => $d->id, 'facture_id' => $f->id + 1000]),
            'montant nul' => array_merge($base, ['facture_id' => $f->id + 1001, 'montant_ht' => '0.00'])] as $cas => $ligne) {
            try {
                DB::table('facturations_devis_026')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_de_la_comptabilite(): void
    {
        $client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
        $d = $this->devisMixte($client);
        $this->http($this->comptable, $this->a)->get('/facturation/devis')->assertOk()->assertSee('Devis à facturer')->assertSee($d->numero);
        $this->http($this->comptable, $this->a)->get('/facturation/devis/'.$d->id.'/nouvelle')->assertOk()->assertSee('Installation')->assertSee('Câblage')->assertDontSee('Télésurveillance');
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Transmettre à la comptabilité');
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Créer la facture');

        $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => '', 'date_facture' => now()->toDateString()])->assertSessionHasErrors('numero');
        self::assertSame(0, Facture::query()->count());
        $rep = $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => 'FA-HTTP-1', 'date_facture' => now()->toDateString(), 'delai_jours' => '45']);
        $facture = Facture::query()->where('numero', 'FA-HTTP-1')->firstOrFail();
        $rep->assertRedirect('/factures/'.$facture->id);
        self::assertSame(['230000.00', '36000.00', 45], [$facture->montant_ht, $facture->tva, (int) $facture->delai_jours]);
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('facture FA-HTTP-1')->assertDontSee('Créer la facture');
        $this->http($this->comptable, $this->a)->get('/facturation/devis/'.$d->id.'/nouvelle')->assertRedirect('/facturation/devis');
        $this->http($this->comptable, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => 'FA-HTTP-2', 'date_facture' => now()->toDateString()])->assertSessionHasErrors('devis');
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=facture')->assertOk()->assertSee('FA-HTTP-1');
        $this->http($this->comptable, $this->a)->get('/factures/'.$facture->id)->assertOk();
    }

    public function test_droits_et_isolation_par_requetes_http(): void
    {
        $d = $this->devisMixte();
        $corps = ['numero' => 'FA-X', 'date_facture' => now()->toDateString()];
        $this->http($this->commercial, $this->a)->get('/facturation/devis')->assertForbidden();
        $this->http($this->commercial, $this->a)->post('/facturation/devis/'.$d->id, $corps)->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->get('/facturation/devis')->assertOk();
        $this->http($this->lecteurGroupe, $this->a)->post('/facturation/devis/'.$d->id, $corps)->assertForbidden();
        $this->http($this->directionB, $this->b)->get('/facturation/devis/'.$d->id.'/nouvelle')->assertNotFound();
        $this->http($this->directionB, $this->b)->post('/facturation/devis/'.$d->id, $corps)->assertNotFound();
        self::assertSame(0, Facture::query()->count());
        self::assertSame(200, $this->http($this->comptable, $this->a)->get('/factures/nouvelle')->getStatusCode(), 'les routes de factures existantes restent intactes');
    }

    public function test_collaborateur_comptable_dune_societe_prestataire_facture_pour_la_cliente(): void
    {
        $d = $this->devisMixte();
        $aurion = $this->membre('comptable', $this->p, $this->p);
        $nexora = $this->membre('commercial', $this->p, $this->p);
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'comptabilite');
        app(MandatsService024::class)->creer($this->admin, $this->p, $this->a, 'commercial');

        $this->http($aurion, $this->a)->get('/facturation/devis')->assertOk()->assertSee($d->numero);
        $this->http($aurion, $this->a)->post('/facturation/devis/'.$d->id, ['numero' => 'FA-AUR-1', 'date_facture' => now()->toDateString()])->assertRedirect();
        $facture = Facture::query()->where('numero', 'FA-AUR-1')->firstOrFail();
        self::assertSame($this->a, (int) $facture->societe_id, 'la facture appartient à la société cliente');
        self::assertSame($aurion->id, (int) DB::table('facturations_devis_026')->where('devis_id', $d->id)->value('created_by'));
        // Le profil « comptabilité » n'ouvre pas le module commercial ; le profil « commercial » n'ouvre pas la facturation.
        $this->http($aurion, $this->a)->get('/commercial/devis')->assertForbidden();
        $this->http($nexora, $this->a)->get('/facturation/devis')->assertForbidden();
    }

    public function test_routes_et_chaine_de_securite(): void
    {
        foreach (['factures.devis.index' => 'GET', 'factures.devis.create' => 'GET', 'factures.devis.store' => 'POST'] as $nom => $methode) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            self::assertContains($methode, $route->methods(), $nom);
            $mw = $route->gatherMiddleware();
            self::assertContains('auth', $mw, $nom);
            self::assertContains(VerifierMfaFortitude::class, $mw, $nom);
            self::assertContains(LectureGroupeSeulement::class, $mw, $nom);
            self::assertSame('facturation', \App\Support\ModulesSocietes022::moduleRoute($nom), $nom);
        }
        self::assertStringStartsWith('facturation/devis', Route::getRoutes()->getByName('factures.devis.index')->uri());
    }
}
```

### FILE: tests/Feature/PerformanceDevisNatifs026FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\PerformanceCommerciale021K;
use App\Services\PilotageDirection021L;
use App\Support\PerformanceDevisNatifs026;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class PerformanceDevisNatifs026FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private int $c1;
    private int $c2;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('026');
        $this->c1 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Un', 'user_id' => $this->commercial->id, 'actif' => 1]);
        $this->c2 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Deux', 'actif' => 1]);
        $this->client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function lire(?int $agence = null, ?int $societe = null): array
    {
        return app(PerformanceCommerciale021K::class)->lire($societe ?? $this->a, now()->format('Y-m'), now()->format('Y-m'), $agence);
    }

    private function ligneDe(array $bilan, int $commercial): object
    {
        foreach ($bilan['rows'] as $r) {
            if ($r->id === $commercial) {
                return $r;
            }
        }
        self::fail('Commercial absent du bilan : '.$commercial);
    }

    /** Jeu de données : 2 devis historiques + 1 proforma pour C1 ; 5 devis natifs de statuts et d'attributions variés. */
    private function jeuComplet(): array
    {
        DB::table('proformas')->insert(['societe_id' => $this->a, 'date_validation' => now()->toDateString(), 'client_id' => $this->client,
            'commercial_id' => $this->c1, 'vente_ht' => '100000.00']);
        foreach (['valide', 'en_cours'] as $etat) {
            DB::table('devis')->insert(['societe_id' => $this->a, 'date_devis' => now()->toDateString(), 'nom' => 'Devis V2 '.$etat, 'etat' => $etat, 'commercial_id' => $this->c1]);
        }
        app(PerformanceCommerciale021K::class)->objectif($this->a, ['commercial_id' => $this->c1, 'periode' => now()->format('Y-m'),
            'objectif_proformas_ht' => '700000.00', 'objectif_contrats' => 0, 'objectif_visites' => 0], $this->admin->id);

        $n1 = $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $this->client]),
            [$this->ligne('Installation', 'ponctuel', '1', '100000.00', '0', '0'), $this->ligne('Télésurveillance', 'mensuel', '1', '30000.00'), $this->ligne('Maintenance', 'annuel', '1', '120000.00')]);
        $this->connecter($this->commercial, $this->a);
        $n2 = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('Matériel', 'ponctuel', '1', '50000.00')]);
        $this->svc->envoyer($this->commercial, (int) $n2->id);
        $n3 = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client, 'commercial_id' => $this->c2]), [$this->ligne('Extension', 'ponctuel', '1', '40000.00')]);
        $this->svc->envoyer($this->commercial, (int) $n3->id);
        $this->svc->refuser($this->commercial, (int) $n3->id, 'Budget insuffisant', false);
        $n4 = $this->devisAccepte($this->direction, $this->a, $this->donnees(['client_id' => $this->client]), [$this->ligne('Fourniture', 'ponctuel', '1', '20000.00', '0', '0')]);
        $this->connecter($this->commercial, $this->a);
        $n5 = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('Brouillon', 'ponctuel', '1', '99000.00')]);
        return compact('n1', 'n2', 'n3', 'n4', 'n5');
    }

    public function test_les_devis_natifs_sont_integres_au_calcul_par_commercial(): void
    {
        $this->jeuComplet();
        $bilan = $this->lire();
        $c1 = $this->ligneDe($bilan, $this->c1);
        self::assertSame([1, '100000.00'], [$c1->proformas, $c1->proformas_ht], 'données V2 inchangées');
        self::assertSame([4, 2], [$c1->devis, $c1->devis_valides], '2 devis V2 + 2 natifs émis ; 1 + 1 validés');
        self::assertEqualsWithDelta(50.0, $c1->taux_devis, 0.001);
        self::assertSame([1, '250000.00', '40000.00'], [$c1->natifs_acceptes, $c1->natifs_ht, $c1->natifs_recurrent], 'production signée et récurrent mensuel (30 000 + 120 000/12)');
        self::assertEqualsWithDelta(50.0, $c1->taux_objectif, 0.001, '(100 000 + 250 000) / 700 000');
        $c2 = $this->ligneDe($bilan, $this->c2);
        self::assertSame([1, 0, '0.00', 0], [$c2->devis, $c2->devis_valides, $c2->natifs_ht, $c2->natifs_acceptes], 'un devis refusé compte dans la cohorte, pas dans la production');
        self::assertSame([1, 1], [$bilan['non_attribues']['devis'], $bilan['non_attribues']['proformas']], 'devis sans commercial = non attribué, jamais imputé par défaut');
        self::assertSame('350000.00', $bilan['total_attribue']);
        self::assertCount(1, $bilan['months']);
        self::assertSame([now()->format('m/Y'), '370000.00'], [$bilan['months'][0]['label'], $bilan['months'][0]['montant']], 'proforma + tous les devis natifs acceptés du mois');
    }

    public function test_la_production_suit_la_date_dacceptation_et_la_cohorte_la_date_du_devis(): void
    {
        $n = $this->jeuComplet();
        DB::table('devis_commerciaux_025')->where('id', $n['n1']->id)->update(['date_decision' => now()->subYear()->toDateString()]);
        $c1 = $this->ligneDe($this->lire(), $this->c1);
        self::assertSame([0, '0.00', '0.00'], [$c1->natifs_acceptes, $c1->natifs_ht, $c1->natifs_recurrent], 'accepté hors période : pas de production');
        self::assertSame([4, 2], [$c1->devis, $c1->devis_valides], 'la cohorte reste datée du devis');
        $mois = $this->lire()['months'];
        self::assertSame('120000.00', $mois[0]['montant'], '100 000 (proforma V2) + 20 000 (devis sans commercial) seulement');
    }

    public function test_filtre_dagence_utilise_lagence_du_client(): void
    {
        $this->jeuComplet();
        $agence = (int) DB::table('agences')->insertGetId(['societe_id' => $this->a, 'code' => 'AGN', 'nom' => 'Agence Nord']);
        $clientNord = $this->client($this->a, 'CLN', 'Client Nord', $agence);
        $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $clientNord]), [$this->ligne('Pose', 'ponctuel', '1', '10000.00', '0', '0')]);
        $prospectSeul = $this->prospect($this->a);
        $this->devisAccepte($this->commercial, $this->a, $this->donnees(['prospect_id' => $prospectSeul]), [$this->ligne('Sans client', 'ponctuel', '1', '5000.00', '0', '0')]);

        $c1 = $this->ligneDe($this->lire($agence), $this->c1);
        self::assertSame([1, '10000.00', 1, 1], [$c1->natifs_acceptes, $c1->natifs_ht, $c1->devis, $c1->devis_valides],
            'seul le devis du client de l’agence ; les devis sans client ou d’une autre agence sont exclus');
        $tous = $this->ligneDe($this->lire(), $this->c1);
        self::assertSame(['265000.00', 3], [$tous->natifs_ht, $tous->natifs_acceptes], 'hors filtre, tout est compté (devis sans client inclus)');
    }

    public function test_isolation_entre_societes(): void
    {
        $this->jeuComplet();
        $cB = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->b, 'nom' => 'Commercial B', 'actif' => 1]);
        $commercialB = $this->membre('commercial', $this->b);
        DB::table('commerciaux')->where('id', $cB)->update(['user_id' => $commercialB->id]);
        $this->devisAccepte($commercialB, $this->b, $this->donnees(['client_id' => $this->client($this->b, 'CLB1')]), [$this->ligne('Pose B', 'ponctuel', '1', '77000.00', '0', '0')]);

        self::assertSame('350000.00', $this->lire()['total_attribue'], 'société A inchangée');
        $bilanB = $this->lire(null, $this->b);
        self::assertSame(['77000.00', '77000.00'], [$this->ligneDe($bilanB, $cB)->natifs_ht, $bilanB['total_attribue']]);
        self::assertSame([0, 0], [$bilanB['non_attribues']['devis'], $bilanB['non_attribues']['proformas']]);
    }

    public function test_fusion_mensuelle_conserve_la_serie_historique_et_reste_triee(): void
    {
        $this->jeuComplet();
        $debut = now()->startOfMonth()->subMonths(3)->toDateString();
        $fin = now()->endOfMonth()->toDateString();
        $historique = [(object) ['mois' => (int) now()->subMonths(2)->format('n'), 'annee' => (int) now()->subMonths(2)->format('Y'), 'montant' => '5.00'],
            (object) ['mois' => (int) now()->format('n'), 'annee' => (int) now()->format('Y'), 'montant' => '1000.00']];
        $fusion = PerformanceDevisNatifs026::fusionnerMensuels($historique, $this->a, $debut, $fin, null);
        self::assertSame(2, count($fusion));
        self::assertSame('5.00', $fusion[0]->montant, 'mois antérieur conservé');
        self::assertSame('271000.00', $fusion[1]->montant, '1 000 historiques + 270 000 natifs acceptés ce mois');
        self::assertSame([], PerformanceDevisNatifs026::fusionnerMensuels([], $this->b, $debut, $fin, null), 'aucune donnée pour une autre société');
    }

    public function test_pilotage_direction_et_pages_reprennent_les_devis_natifs(): void
    {
        $this->jeuComplet();
        $rapport = app(PilotageDirection021L::class)->lire($this->a, (int) now()->format('Y'));
        self::assertSame('370000.00', $rapport['production_validee_ht']);
        self::assertSame('350000.00', $rapport['production_attribuee_ht']);
        self::assertSame(1, $rapport['proformas_non_attribuees']);
        self::assertSame($this->c1, $rapport['commerciaux'][0]->id, 'classement : 350 000 pour le premier commercial');
        self::assertSame('Commercial Un', $rapport['commerciaux'][0]->nom);

        $page = $this->http($this->direction, $this->a)->get('/commercial/performance')->assertOk();
        $page->assertSee('dont devis natifs')->assertSee('Récurrent mensuel natif')->assertSee('250 000')->assertSee('350 000 Ar');
        $this->http($this->direction, $this->a)->get('/direction/pilotage')->assertOk()->assertSee('350 000 Ar');
    }
}
```

### FILE: tests/Feature/AttributionCommercial026FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DevisCommercial025;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class AttributionCommercial026FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private int $c1;
    private int $c2;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('026');
        $this->c1 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Un', 'user_id' => $this->commercial->id, 'actif' => 1]);
        $this->c2 = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Commercial Deux', 'actif' => 1]);
        $this->client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function creer(\App\Models\User $acteur, array $sur = []): DevisCommercial025
    {
        $this->connecter($acteur, $this->a);
        return $this->svc->creer($acteur, $this->donnees(['client_id' => $this->client] + $sur), [$this->ligne('Prestation', 'ponctuel', '1', '1000.00')]);
    }

    public function test_commercial_par_defaut_est_celui_du_compte_connecte(): void
    {
        self::assertSame($this->c1, (int) $this->creer($this->commercial)->commercial_id, 'compte lié à un commercial');
        self::assertSame($this->c2, (int) $this->creer($this->commercial, ['commercial_id' => $this->c2])->commercial_id, 'choix explicite prioritaire');
        self::assertNull($this->creer($this->direction)->commercial_id, 'compte non lié : devis non attribué');
        DB::table('commerciaux')->where('id', $this->c1)->update(['actif' => 0]);
        self::assertNull($this->creer($this->commercial)->commercial_id, 'un commercial inactif n’est jamais attribué par défaut');
    }

    public function test_reattribution_a_tout_statut_avec_audit_et_sans_bruit(): void
    {
        $d = $this->creer($this->direction);
        $audits = fn () => DB::table('audit_log')->where('table_name', 'devis_commerciaux_025')->where('row_id', $d->id)->where('action', 'update')->count();
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, $this->c2);
        self::assertSame([$this->c2, 1], [(int) $d->fresh()->commercial_id, $audits()]);
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, $this->c2);
        self::assertSame(1, $audits(), 'même valeur : aucune écriture ni audit');
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, null);
        self::assertNull($d->fresh()->commercial_id);
        self::assertSame(2, $audits());

        $this->svc->envoyer($this->direction, (int) $d->id);
        $this->svc->accepter($this->direction, (int) $d->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
        $this->svc->attribuerCommercial($this->direction, (int) $d->id, $this->c1);
        $d->refresh();
        self::assertSame(['accepte', $this->c1], [$d->statut, (int) $d->commercial_id], 'attribuable même après acceptation, sans toucher au statut');
    }

    public function test_attribution_refusee_pour_un_commercial_inconnu_inactif_ou_dune_autre_societe(): void
    {
        $d = $this->creer($this->direction);
        $cB = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->b, 'nom' => 'Commercial B', 'actif' => 1]);
        $inactif = (int) DB::table('commerciaux')->insertGetId(['societe_id' => $this->a, 'nom' => 'Inactif', 'actif' => 0]);
        foreach ([$cB, $inactif, 999999] as $mauvais) {
            $this->refus(fn () => $this->svc->attribuerCommercial($this->direction, (int) $d->id, $mauvais), 'commercial_id', 'commercial '.$mauvais);
        }
        self::assertNull($d->fresh()->commercial_id);
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->svc->attribuerCommercial($interdit, (int) $d->id, $this->c1);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
    }

    public function test_attribution_par_requetes_http(): void
    {
        $d = $this->creer($this->direction);
        $url = '/commercial/devis/'.$d->id.'/attribuer';
        $this->http($this->comptable, $this->a)->post($url, ['commercial_id' => $this->c1])->assertForbidden();
        $this->http($this->directionB, $this->b)->post($url, ['commercial_id' => $this->c1])->assertNotFound();
        $this->http($this->direction, $this->a)->post($url, ['commercial_id' => $this->c2])->assertRedirect('/commercial/devis/'.$d->id);
        self::assertSame($this->c2, (int) $d->fresh()->commercial_id);
        $this->http($this->direction, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Commercial Deux')->assertSee('Commercial en charge');
        $this->http($this->direction, $this->a)->post($url, ['commercial_id' => ''])->assertRedirect();
        self::assertNull($d->fresh()->commercial_id);
        $this->http($this->direction, $this->a)->post($url, ['commercial_id' => 'abc'])->assertSessionHasErrors('commercial_id');
        $this->http($this->direction, $this->a)->get('/commercial/devis/'.$d->id)->assertSee('Non attribué');
    }
}
```

### FILE: phpunit.fortitude026.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 026 — Facturation des devis et performance commerciale">
        <file>tests/Unit/PerformanceDevisNatifs026UnitTest.php</file>
        <file>tests/Feature/FacturationDevis026FeatureTest.php</file>
        <file>tests/Feature/PerformanceDevisNatifs026FeatureTest.php</file>
        <file>tests/Feature/AttributionCommercial026FeatureTest.php</file>
    </testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

### FILE: GUIDE_026_FACTURATION_ET_PERFORMANCE.md | MODE: create
````markdown
# Livraison 026 — Facturation des devis et performance commerciale

Prérequis : livraisons 022, 024 et 025 installées. Cette livraison **remplace 7 fichiers de la 025** (sauvegardés dans
`.fortitude_backups`) et modifie 4 fichiers existants par script (021K, pilotage 021L).

## Ce que la livraison ajoute

### 1. Facturation des lignes ponctuelles d'un devis accepté
- Nouvel écran **Devis à facturer** (menu Facturation) : liste des devis acceptés qui comportent des lignes ponctuelles (installation, matériel,
  prestation unique), avec leur état (à facturer, déjà facturé).
- La comptabilité crée la **facture ordinaire** (même action que la saisie manuelle, même journalisation) : le montant HT et la TVA sont repris
  **à l'identique des lignes du devis**. Les lignes récurrentes ne sont pas facturées ici : elles relèvent du contrat.
  Facture (ponctuel) + une période de contrat (récurrent) = total du devis.
- Une seule facture par devis (contrainte d'unicité en base) ; la fiche du devis renvoie vers la facture, ou signale « à transmettre à la comptabilité ».
- Si le devis n'a pas encore de client : choix d'un client existant, ou création à partir du prospect (réservée à la direction, règle existante).
- Indicateur « Ponctuel à facturer » sur le tableau de bord des devis et dans le pipeline du groupe.
- Un collaborateur comptable d'une société prestataire (mandat « comptabilité », 024) peut facturer pour la société cliente ; il n'accède pas pour autant
  au module commercial. Les restrictions par module (022) restent applicables.

### 2. Devis natifs dans la performance commerciale (021K) et le pilotage direction (021L)
- **Cohorte « devis »** : les devis natifs émis (envoyé, accepté, refusé) datés de la période s'ajoutent aux devis historiques ; validés = acceptés.
- **Production** : le montant HT d'un devis accepté entre dans la production à sa **date d'acceptation**, comme une proforma validée ; il compte pour le
  taux de réalisation de l'objectif, le total attribué et la courbe mensuelle. Nouvelles colonnes : « dont devis natifs » et « Récurrent mensuel natif ».
- **Attribution** : le commercial du devis est celui indiqué, sinon celui lié au compte qui l'a créé. Un devis sans commercial est **non attribué**
  (jamais imputé par défaut). Le commercial se change à tout moment depuis la fiche du devis (audit).
- Filtre d'agence : agence du client ; un devis sans client est exclu d'un filtre d'agence.
- Le pilotage direction (classement et production des commerciaux) reprend les mêmes chiffres.

## Installation
```cmd
php apply_patch.php livraison_026_facturation_et_performance.md
php artisan migrate
php apply_edits_026.php
php apply_nav_026.php
php artisan optimize:clear
```
Les deux scripts sont sans danger si vous les relancez et sauvegardent les fichiers modifiés dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1` (supprime les liens devis-facture ; les factures restent).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude026.xml
vendor\bin\phpunit -c phpunit.fortitude025.xml
vendor\bin\phpunit -c phpunit.fortitude021k.xml
vendor\bin\phpunit -c phpunit.fortitude021l.xml
```

## Recette manuelle
1. Créer un devis avec une ligne ponctuelle (installation) et une ligne mensuelle ; l'envoyer ; enregistrer l'acceptation.
2. Fiche du devis : « À facturer ». Compte comptable : Facturation > Devis à facturer > Facturer ; saisir le numéro ; la facture est créée avec
   le HT et la TVA des lignes ponctuelles, la fiche du devis affiche « Facturé : facture … ».
3. Convertir le même devis en contrat : le montant du contrat est celui de la ligne mensuelle seulement.
4. Commercial > Performance : la production et l'objectif tiennent compte du devis accepté ; la colonne « dont devis natifs » le détaille.
5. Fiche d'un devis sans commercial : l'attribuer ; il quitte les documents non attribués.
6. Direction > Pilotage : la production et le classement incluent le devis.

## Limites connues
- Facturation en une fois de **toutes** les lignes ponctuelles (pas de facturation partielle ni d'acompte).
- Si la facture est annulée par un avoir, le lien avec le devis est conservé (historique) : le devis reste « facturé ».
- La production native est comptée à l'acceptation du devis (équivalent d'une proforma validée), pas à l'encaissement.
- Les données historiques de la V2 ne sont pas modifiées ; leurs devis et proformas restent comptés comme avant.
- Pas de relance automatique des devis ni de moteur PDF serveur (impression du navigateur).
````
