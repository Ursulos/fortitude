# Livraison 027 — Facturation par tranches et relances de devis

Installation : voir GUIDE_027_TRANCHES_ET_RELANCES.md.
1. `php apply_patch.php livraison_027_tranches_et_relances.md`
2. `php artisan migrate`
3. `php apply_nav_027.php`

### FILE: database/migrations/2026_11_05_027000_tranches_et_relances_devis_027.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 1) Facturation par tranches : un devis peut donner lieu à plusieurs factures (acompte, tranches intermédiaires, solde).
 *    Les liens existants (une facture pour tout le ponctuel) deviennent des « solde » de rang 1 : aucune donnée à reprendre.
 * 2) Journal des relances de devis (qui a relancé quel client, quand, comment, et quand relancer à nouveau).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->enum('nature', ['acompte', 'intermediaire', 'solde'])->default('solde');
            $t->unsignedSmallInteger('rang')->default(1);
            // Le nouvel index commence par devis_id : il sert aussi la clé étrangère avant la suppression de l'ancien.
            $t->unique(['devis_id', 'rang'], 'uq_027_devis_rang');
        });
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->dropUnique('uq_026_devis');
        });
        DB::statement('ALTER TABLE facturations_devis_026 ADD CONSTRAINT chk_027_rang CHECK (rang >= 1)');

        Schema::create('relances_devis_027', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('devis_id');
            $t->date('date_relance');
            $t->enum('canal', ['telephone', 'email', 'visite', 'whatsapp', 'autre']);
            $t->string('note', 500);
            $t->date('prochaine_relance')->nullable();
            $t->unsignedInteger('created_by')->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['devis_id', 'id'], 'ix_027_devis');
            $t->index(['societe_id', 'prochaine_relance'], 'ix_027_societe');
            $t->foreign('societe_id', 'fk_027_societe')->references('id')->on('societes');
            $t->foreign('devis_id', 'fk_027_devis')->references('id')->on('devis_commerciaux_025');
            $t->foreign('created_by', 'fk_027_created_by')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE relances_devis_027 ADD CONSTRAINT chk_027_prochaine CHECK (prochaine_relance IS NULL OR prochaine_relance > date_relance)');
    }

    /** Retour arrière : les tranches au-delà de la première ne peuvent plus exister (les factures, elles, restent intactes). */
    public function down(): void
    {
        Schema::dropIfExists('relances_devis_027');
        DB::table('facturations_devis_026')->where('rang', '>', 1)->delete();
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->unique('devis_id', 'uq_026_devis');
        });
        DB::statement('ALTER TABLE facturations_devis_026 DROP CONSTRAINT chk_027_rang');
        Schema::table('facturations_devis_026', static function (Blueprint $t): void {
            $t->dropUnique('uq_027_devis_rang');
            $t->dropColumn(['nature', 'rang']);
        });
    }
};
```

### FILE: app/Support/CalculTranche027.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Facturation par tranches des lignes ponctuelles d'un devis, en décimal exact.
 * La TVA de chaque tranche est la part du total proportionnelle au HT cumulé facturé, arrondie sur le CUMUL :
 * la dernière tranche (solde) rétablit exactement le total de TVA du devis, sans dérive d'arrondi.
 */
final class CalculTranche027
{
    public const MAX_TRANCHES = 12;

    /** Montant HT d'un acompte exprimé en pourcentage du total ponctuel HT (arrondi au centime, demi supérieur). */
    public static function htDepuisPourcentage(string $totalHt, string $pourcent): string
    {
        return (string) BigDecimal::of($totalHt)->multipliedBy($pourcent)->dividedBy('100', 2, RoundingMode::HalfUp);
    }

    /** TVA de la tranche qui porte le HT facturé cumulé à $factureHtApres. */
    public static function tva(string $totalHt, string $totalTva, string $factureHtApres, string $factureTvaAvant): string
    {
        $apres = BigDecimal::of($factureHtApres);
        if ($apres->isGreaterThanOrEqualTo($totalHt)) {
            $cumul = BigDecimal::of($totalTva)->toScale(2);
        } else {
            $cumul = BigDecimal::of($totalTva)->multipliedBy($apres)->dividedBy($totalHt, 2, RoundingMode::HalfUp);
        }
        $tranche = $cumul->minus($factureTvaAvant);
        return (string) ($tranche->isNegative() ? BigDecimal::zero()->toScale(2) : $tranche->toScale(2));
    }

    /** « solde » si la tranche épuise le reste, sinon « acompte » pour la première et « intermediaire » ensuite. */
    public static function nature(string $resteHtAvant, string $trancheHt, int $rang): string
    {
        if (BigDecimal::of($trancheHt)->isEqualTo($resteHtAvant)) {
            return 'solde';
        }
        return $rang === 1 ? 'acompte' : 'intermediaire';
    }
}
```

### FILE: app/Services/RelancesDevis027.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\DevisCommercial025;
use App\Models\User;
use App\Support\AccesDevis025;
use App\Support\SocieteActive;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Relances de devis. Aucune tâche planifiée : la liste « à relancer » est CALCULÉE à chaque lecture à partir de l'état des devis
 * et du journal des relances, par une règle unique (appliquer) partagée par la liste, le tableau de bord et le pipeline du groupe.
 *
 * Règle — un devis ENVOYÉ, valable ou expiré depuis moins de 30 jours, est « à relancer » si :
 *   - jamais relancé : envoyé depuis 5 jours ou plus, OU valable encore 7 jours ou moins (ou déjà expiré) ;
 *   - déjà relancé : la date de prochaine relance prévue est atteinte ; à défaut de date prévue, 3 jours se sont écoulés depuis la dernière relance.
 * Un devis expiré depuis plus de 30 jours et toujours « envoyé » est « à clôturer » (refus ou annulation à saisir).
 */
final class RelancesDevis027
{
    public const CANAUX = ['telephone' => 'Téléphone', 'email' => 'E-mail', 'visite' => 'Visite', 'whatsapp' => 'WhatsApp', 'autre' => 'Autre'];
    public const CATEGORIES = ['echeance' => 'Validité proche', 'rappel' => 'Rappel prévu', 'expire' => 'Expiré récemment', 'sans_reponse' => 'Sans réponse'];
    public const SANS_REPONSE_JOURS = 5;
    public const ECHEANCE_JOURS = 7;
    public const PAUSE_JOURS = 3;
    public const CLOTURE_JOURS = 30;

    /**
     * Applique la règle « à relancer » à une requête sur devis_commerciaux_025 (alias ou nom de table $t).
     * Ajoute les jointures « ld » (dernière relance) et « lr » (son détail).
     */
    public static function appliquer($q, string $t, ?string $aujourdhui = null): void
    {
        $aujourdhui ??= now()->toDateString();
        $sansReponse = now()->parse($aujourdhui)->subDays(self::SANS_REPONSE_JOURS)->toDateString();
        $echeance = now()->parse($aujourdhui)->addDays(self::ECHEANCE_JOURS)->toDateString();
        $plancher = now()->parse($aujourdhui)->subDays(self::CLOTURE_JOURS)->toDateString();
        $dernieres = DB::table('relances_devis_027 as r1')->selectRaw('r1.devis_id, MAX(r1.id) AS dernier_id')->groupBy('r1.devis_id');
        $q->leftJoinSub($dernieres, 'ld', 'ld.devis_id', '=', $t.'.id')
            ->leftJoin('relances_devis_027 as lr', 'lr.id', '=', 'ld.dernier_id')
            ->where($t.'.statut', 'envoye')
            ->where($t.'.date_validite', '>=', $plancher)
            ->where(static function ($w) use ($t, $aujourdhui, $sansReponse, $echeance): void {
                $w->where(static function ($x) use ($t, $sansReponse, $echeance): void {
                    $x->whereNull('lr.id')->where(static function ($y) use ($t, $sansReponse, $echeance): void {
                        $y->where($t.'.date_envoi', '<=', $sansReponse)->orWhere($t.'.date_validite', '<=', $echeance);
                    });
                })->orWhere(static function ($x) use ($aujourdhui): void {
                    $x->whereNotNull('lr.id')
                        ->whereRaw('COALESCE(lr.prochaine_relance, DATE_ADD(lr.date_relance, INTERVAL '.self::PAUSE_JOURS.' DAY)) <= ?', [$aujourdhui]);
                });
            });
    }

    /** Devis envoyés expirés depuis plus de 30 jours : à clôturer. */
    public static function appliquerACloturer($q, string $t, ?string $aujourdhui = null): void
    {
        $aujourdhui ??= now()->toDateString();
        $q->where($t.'.statut', 'envoye')->where($t.'.date_validite', '<', now()->parse($aujourdhui)->subDays(self::CLOTURE_JOURS)->toDateString());
    }

    /** @return array<int, array{a_relancer: int, a_cloturer: int}> par société */
    public static function comptesParSociete(?int $societe): array
    {
        $sorties = [];
        $q = DB::table('devis_commerciaux_025 as d');
        self::appliquer($q, 'd');
        if ($societe !== null) {
            $q->where('d.societe_id', $societe);
        }
        foreach ($q->selectRaw('d.societe_id, COUNT(*) AS n')->groupBy('d.societe_id')->get() as $r) {
            $sorties[(int) $r->societe_id] = ['a_relancer' => (int) $r->n, 'a_cloturer' => 0];
        }
        $c = DB::table('devis_commerciaux_025 as d');
        self::appliquerACloturer($c, 'd');
        if ($societe !== null) {
            $c->where('d.societe_id', $societe);
        }
        foreach ($c->selectRaw('d.societe_id, COUNT(*) AS n')->groupBy('d.societe_id')->get() as $r) {
            $sorties[(int) $r->societe_id] ??= ['a_relancer' => 0, 'a_cloturer' => 0];
            $sorties[(int) $r->societe_id]['a_cloturer'] = (int) $r->n;
        }
        return $sorties;
    }

    /** Liste de travail de la société active, la plus urgente d'abord. */
    public function liste(?string $categorie = null): Builder
    {
        $t = 'devis_commerciaux_025';
        $aujourdhui = now()->toDateString();
        $echeance = now()->addDays(self::ECHEANCE_JOURS)->toDateString();
        $q = DevisCommercial025::query()
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', $t.'.client_id')->on('c.societe_id', '=', $t.'.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', $t.'.prospect_id')->on('p.societe_id', '=', $t.'.societe_id'));
        self::appliquer($q, $t);
        $q->select($t.'.*', 'c.nom as client_nom', 'p.nom as prospect_nom', 'c.email as client_email', 'p.email as prospect_email',
            'lr.date_relance as derniere_relance', 'lr.canal as dernier_canal', 'lr.prochaine_relance as prochaine_relance',
            DB::raw('(SELECT COUNT(*) FROM relances_devis_027 x WHERE x.devis_id = '.$t.'.id) AS nb_relances'));
        match ($categorie) {
            'expire' => $q->where($t.'.date_validite', '<', $aujourdhui),
            'echeance' => $q->where($t.'.date_validite', '>=', $aujourdhui)->where($t.'.date_validite', '<=', $echeance),
            'rappel' => $q->where($t.'.date_validite', '>', $echeance)->whereNotNull('lr.prochaine_relance')->where('lr.prochaine_relance', '<=', $aujourdhui),
            'sans_reponse' => $q->where($t.'.date_validite', '>', $echeance)->whereNull('lr.prochaine_relance'),
            default => null,
        };
        return $q->orderByRaw('CASE WHEN '.$t.'.date_validite >= ? AND '.$t.'.date_validite <= ? THEN 0 WHEN lr.prochaine_relance IS NOT NULL AND lr.prochaine_relance <= ? THEN 1 WHEN '.$t.'.date_validite < ? THEN 2 ELSE 3 END',
            [$aujourdhui, $echeance, $aujourdhui, $aujourdhui])->orderBy($t.'.date_validite')->orderBy($t.'.id');
    }

    /** Catégorie d'affichage d'une ligne de la liste (même priorité que le tri). */
    public static function categorie(object $ligne, ?string $aujourdhui = null): string
    {
        $aujourdhui ??= now()->toDateString();
        $echeance = now()->parse($aujourdhui)->addDays(self::ECHEANCE_JOURS)->toDateString();
        $validite = (string) $ligne->date_validite;
        if ($validite < $aujourdhui) {
            return 'expire';
        }
        if ($validite <= $echeance) {
            return 'echeance';
        }
        return ($ligne->prochaine_relance ?? null) !== null && (string) $ligne->prochaine_relance <= $aujourdhui ? 'rappel' : 'sans_reponse';
    }

    /** @param array{date_relance?: string, canal?: string, note?: string, prochaine_relance?: ?string} $d */
    public function enregistrer(User $acteur, int $devisId, array $d): void
    {
        abort_unless(AccesDevis025::ecrire($acteur), 403);
        abort_unless((int) Auth::id() === (int) $acteur->id, 403);
        $societe = SocieteActive::id($acteur);
        $canal = (string) ($d['canal'] ?? '');
        if (! array_key_exists($canal, self::CANAUX)) {
            throw ValidationException::withMessages(['canal' => 'Canal de relance inconnu.']);
        }
        $note = trim((string) ($d['note'] ?? ''));
        if (mb_strlen($note) < 3 || mb_strlen($note) > 500) {
            throw ValidationException::withMessages(['note' => 'Note obligatoire (3 à 500 caractères) : ce qui a été dit ou convenu.']);
        }
        $date = $this->date((string) ($d['date_relance'] ?? now()->toDateString()), 'date_relance');
        $prochaine = ($d['prochaine_relance'] ?? null) === null || $d['prochaine_relance'] === '' ? null : $this->date((string) $d['prochaine_relance'], 'prochaine_relance');
        if ($date > now()->toDateString()) {
            throw ValidationException::withMessages(['date_relance' => 'La date de relance ne peut pas être dans le futur.']);
        }
        if ($prochaine !== null && ($prochaine <= $date || $prochaine > now()->addDays(365)->toDateString())) {
            throw ValidationException::withMessages(['prochaine_relance' => 'La prochaine relance doit suivre la relance et tenir dans l’année.']);
        }
        DB::transaction(function () use ($acteur, $societe, $devisId, $canal, $note, $date, $prochaine): void {
            $devis = DevisCommercial025::query()->whereKey($devisId)->lockForUpdate()->firstOrFail();
            if ($devis->statut !== 'envoye') {
                throw ValidationException::withMessages(['devis' => 'Seul un devis envoyé peut être relancé.']);
            }
            if ($date < (string) $devis->date_envoi) {
                throw ValidationException::withMessages(['date_relance' => 'La relance ne peut pas précéder l’envoi du devis ('.$devis->date_envoi.').']);
            }
            $id = DB::table('relances_devis_027')->insertGetId(['societe_id' => $societe, 'devis_id' => $devis->id,
                'date_relance' => $date, 'canal' => $canal, 'note' => mb_substr($note, 0, 500),
                'prochaine_relance' => $prochaine, 'created_by' => $acteur->id]);
            DB::table('audit_log')->insert(['societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'relances_devis_027',
                'row_id' => $id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['devis' => $devis->numero, 'canal' => $canal, 'date' => $date, 'prochaine' => $prochaine], JSON_THROW_ON_ERROR)]);
        });
    }

    /** @return list<object> du plus récent au plus ancien */
    public function historique(int $devisId): array
    {
        return DB::table('relances_devis_027 as r')->join('devis_commerciaux_025 as d', 'd.id', '=', 'r.devis_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.created_by')
            ->where('r.devis_id', $devisId)->where('d.societe_id', SocieteActive::id(Auth::user()))
            ->orderByDesc('r.id')->get(['r.date_relance', 'r.canal', 'r.note', 'r.prochaine_relance', 'u.nom as auteur'])->all();
    }

    private function date(string $date, string $champ): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages([$champ => 'Date invalide (AAAA-MM-JJ).']);
        }
        return $date;
    }
}
```

### FILE: app/Services/FacturationDevis026.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Actions\CreerPieceComptable;
use App\Models\Client;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Models\LigneDevisCommercial025;
use App\Models\User;
use App\Support\CalculTranche027;
use App\Support\ModulesSocietes022;
use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Facturation des lignes PONCTUELLES d'un devis accepté, en une fois (solde) ou par tranches : acompte (en % du total ou en montant),
 * tranches intermédiaires, solde. La comptabilité émet des factures ordinaires (même action que la saisie manuelle) ; les lignes récurrentes
 * relèvent du contrat. Le HT cumulé facturé ne dépasse jamais le total ponctuel ; la TVA est répartie sur le cumul (voir CalculTranche027),
 * de sorte que la somme des factures égale exactement le total du devis.
 */
final class FacturationDevis026
{
    public const MODES = ['solde', 'pourcentage', 'montant'];

    /**
     * Devis acceptés ayant au moins une ligne ponctuelle de montant positif, avec leur situation de facturation.
     * Statuts : a_facturer (reste à facturer), partiel (déjà facturé en partie), solde (entièrement facturé), facture (au moins une facture).
     */
    public function requete(?string $statut = null): Builder
    {
        $ponctuel = DB::table('lignes_devis_commerciaux_025')->where('frequence', 'ponctuel')->groupBy('devis_id')
            ->havingRaw('SUM(total_ht) > 0')->selectRaw('devis_id, SUM(total_ht) AS ponctuel_ht, SUM(total_tva) AS ponctuel_tva');
        $factures = DB::table('facturations_devis_026')->groupBy('devis_id')
            ->selectRaw('devis_id, SUM(montant_ht) AS facture_ht, SUM(montant_tva) AS facture_tva, COUNT(*) AS nb_tranches, MAX(facture_id) AS derniere_facture_id');
        $q = DevisCommercial025::query()
            ->joinSub($ponctuel, 'lp', 'lp.devis_id', '=', 'devis_commerciaux_025.id')
            ->leftJoinSub($factures, 'lf', 'lf.devis_id', '=', 'devis_commerciaux_025.id')
            ->leftJoin('factures as fa', 'fa.id', '=', 'lf.derniere_facture_id')
            ->leftJoin('clients as c', static fn ($j) => $j->on('c.id', '=', 'devis_commerciaux_025.client_id')->on('c.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->leftJoin('prospects as p', static fn ($j) => $j->on('p.id', '=', 'devis_commerciaux_025.prospect_id')->on('p.societe_id', '=', 'devis_commerciaux_025.societe_id'))
            ->where('devis_commerciaux_025.statut', 'accepte')
            ->select('devis_commerciaux_025.*', 'lp.ponctuel_ht', 'lp.ponctuel_tva',
                DB::raw('COALESCE(lf.facture_ht, 0) AS facture_ht'), DB::raw('COALESCE(lf.nb_tranches, 0) AS nb_tranches'),
                DB::raw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) AS reste_ht'),
                'lf.derniere_facture_id as facture_id', 'fa.numero as facture_numero',
                'c.nom as client_nom', 'p.nom as prospect_nom');
        match ($statut) {
            'a_facturer' => $q->whereRaw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) > 0'),
            'partiel' => $q->whereNotNull('lf.devis_id')->whereRaw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) > 0'),
            'solde' => $q->whereNotNull('lf.devis_id')->whereRaw('lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) <= 0'),
            'facture' => $q->whereNotNull('lf.devis_id'),
            default => null,
        };
        return $q->orderByRaw('(lp.ponctuel_ht - COALESCE(lf.facture_ht, 0) > 0) DESC')->orderByDesc('devis_commerciaux_025.id');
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

    /** @return array{total_ht: string, total_tva: string, facture_ht: string, facture_tva: string, reste_ht: string, reste_tva: string, nb: int} */
    public function situation(int $devisId): array
    {
        $p = $this->ponctuel($devisId);
        $f = DB::table('facturations_devis_026')->where('devis_id', $devisId)
            ->selectRaw('COALESCE(SUM(montant_ht), 0) AS ht, COALESCE(SUM(montant_tva), 0) AS tva, COUNT(*) AS nb')->first();
        $ht = BigDecimal::of((string) $f->ht)->toScale(2);
        $tva = BigDecimal::of((string) $f->tva)->toScale(2);
        return ['total_ht' => $p['ht'], 'total_tva' => $p['tva'], 'facture_ht' => (string) $ht, 'facture_tva' => (string) $tva,
            'reste_ht' => (string) BigDecimal::of($p['ht'])->minus($ht)->toScale(2),
            'reste_tva' => (string) BigDecimal::of($p['tva'])->minus($tva)->toScale(2), 'nb' => (int) $f->nb];
    }

    /** @return list<object> tranches facturées, dans l'ordre */
    public function tranches(int $devisId): array
    {
        return DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
            ->where('f.devis_id', $devisId)->orderBy('f.rang')
            ->get(['f.rang', 'f.nature', 'fa.id as facture_id', 'fa.numero', 'fa.date_facture', 'f.montant_ht', 'f.montant_tva'])->all();
    }

    /** Dernière facture liée à un devis, si elle existe. */
    public function factureDe(int $devisId): ?object
    {
        return DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
            ->where('f.devis_id', $devisId)->orderByDesc('f.rang')->first(['fa.id', 'fa.numero', 'fa.date_facture', 'f.montant_ht', 'f.montant_tva']);
    }

    /**
     * @param array{numero?: string, date_facture?: string, delai_jours?: mixed, mode?: string, pourcentage?: mixed, montant?: mixed,
     *              client_id?: mixed, creer_client?: bool, client_code?: string, client_nom?: ?string} $d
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
        $mode = (string) ($d['mode'] ?? 'solde');
        if (! in_array($mode, self::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Mode de facturation inconnu.']);
        }

        return DB::transaction(function () use ($acteur, $societe, $devisId, $numero, $date, $delai, $mode, $d): Facture {
            $devis = DevisCommercial025::query()->whereKey($devisId)->lockForUpdate()->firstOrFail();
            if ($devis->statut !== 'accepte') {
                throw ValidationException::withMessages(['devis' => 'Seul un devis accepté peut être facturé.']);
            }
            $sit = $this->situation((int) $devis->id);
            if (BigDecimal::of($sit['total_ht'])->isLessThanOrEqualTo(0)) {
                throw ValidationException::withMessages(['devis' => 'Ce devis n’a aucune ligne ponctuelle à facturer.']);
            }
            if (BigDecimal::of($sit['reste_ht'])->isLessThanOrEqualTo(0)) {
                $derniere = $this->factureDe((int) $devis->id);
                throw ValidationException::withMessages(['devis' => 'Ce devis est déjà entièrement facturé'.($derniere ? ' (dernière facture '.$derniere->numero.')' : '').'.']);
            }
            if ($sit['nb'] >= CalculTranche027::MAX_TRANCHES) {
                throw ValidationException::withMessages(['devis' => 'Nombre maximal de tranches atteint ('.CalculTranche027::MAX_TRANCHES.').']);
            }
            $trancheHt = $this->montantTranche($mode, $d, $sit);

            if ($date > now()->toDateString()) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas être datée dans le futur.']);
            }
            if ($date < (string) $devis->date_decision) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas précéder l’acceptation du devis ('.$devis->date_decision.').']);
            }
            $derniereDate = DB::table('facturations_devis_026 as f')->join('factures as fa', 'fa.id', '=', 'f.facture_id')
                ->where('f.devis_id', $devis->id)->max('fa.date_facture');
            if ($derniereDate !== null && $date < (string) $derniereDate) {
                throw ValidationException::withMessages(['date_facture' => 'La facture ne peut pas précéder la tranche précédente ('.$derniereDate.').']);
            }
            if (Facture::query()->where('numero', $numero)->exists()) {
                throw ValidationException::withMessages(['numero' => 'Ce numéro de facture existe déjà.']);
            }

            $clientId = $devis->client_id === null ? null : (int) $devis->client_id;
            if ($clientId === null && ($d['client_id'] ?? null) !== null && $d['client_id'] !== '') {
                $trouve = Client::query()->whereKey((int) $d['client_id'])->value('id');
                if ($trouve === null) {
                    throw ValidationException::withMessages(['client_id' => 'Client introuvable.']);
                }
                $clientId = (int) $trouve;
            }
            if ($clientId === null) {
                $clientId = app(DevisCommerciaux025::class)->creerClientDepuisProspect($acteur, $societe, $devis, $d);
            }

            $rang = $sit['nb'] + 1;
            $nature = CalculTranche027::nature($sit['reste_ht'], $trancheHt, $rang);
            $trancheTva = CalculTranche027::tva($sit['total_ht'], $sit['total_tva'],
                (string) BigDecimal::of($sit['facture_ht'])->plus($trancheHt)->toScale(2), $sit['facture_tva']);
            $libelle = ['acompte' => 'Acompte', 'intermediaire' => 'Facture intermédiaire', 'solde' => $sit['nb'] === 0 ? 'Facture' : 'Solde'][$nature];

            $facture = app(CreerPieceComptable::class)->facture([
                'numero' => $numero, 'date_facture' => $date, 'client_id' => $clientId,
                'type_service' => mb_substr($libelle.' — devis '.$devis->numero.' — '.$devis->objet, 0, 100),
                'periode_facturee' => null, 'montant_ht' => $trancheHt, 'tva' => $trancheTva,
                'delai_jours' => $delai, 'origine' => 'facture',
                'observations' => $this->observations($devis, $libelle, $rang, $sit, $trancheHt, $trancheTva, $this->ponctuel((int) $devis->id)['lignes']),
            ]);
            DB::table('facturations_devis_026')->insert([
                'societe_id' => $societe, 'devis_id' => $devis->id, 'facture_id' => $facture->id,
                'montant_ht' => $trancheHt, 'montant_tva' => $trancheTva, 'nature' => $nature, 'rang' => $rang, 'created_by' => $acteur->id,
            ]);
            if ($devis->client_id === null) {
                $devis->client_id = $clientId;
                $devis->save();
            }
            DB::table('audit_log')->insert([
                'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => 'facturations_devis_026',
                'row_id' => (int) $devis->id, 'action' => 'create', 'avant' => null,
                'apres' => json_encode(['devis' => $devis->numero, 'facture' => $facture->numero, 'rang' => $rang, 'nature' => $nature,
                    'montant_ht' => $trancheHt, 'montant_tva' => $trancheTva], JSON_THROW_ON_ERROR),
            ]);
            return $facture;
        });
    }

    /** Montant HT de la tranche demandée, validé contre le reste à facturer. */
    private function montantTranche(string $mode, array $d, array $sit): string
    {
        $reste = BigDecimal::of($sit['reste_ht']);
        if ($mode === 'solde') {
            return $sit['reste_ht'];
        }
        $champ = $mode === 'pourcentage' ? 'pourcentage' : 'montant';
        try {
            $saisie = BigDecimal::of(str_replace(',', '.', trim((string) ($d[$champ] ?? ''))));
            $saisie = $saisie->toScale(2);
        } catch (MathException) {
            throw ValidationException::withMessages([$champ => $mode === 'pourcentage' ? 'Pourcentage invalide (2 décimales maximum).' : 'Montant invalide (2 décimales maximum).']);
        }
        if ($mode === 'pourcentage') {
            if ($saisie->isLessThanOrEqualTo(0) || $saisie->isGreaterThanOrEqualTo(100)) {
                throw ValidationException::withMessages(['pourcentage' => 'Le pourcentage doit être compris entre 0 et 100 exclus (utilisez « solde » pour facturer le reste).']);
            }
            $tranche = BigDecimal::of(CalculTranche027::htDepuisPourcentage($sit['total_ht'], (string) $saisie));
        } else {
            $tranche = $saisie;
        }
        if ($tranche->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages([$champ => 'Le montant de la tranche doit être strictement positif.']);
        }
        if ($tranche->isGreaterThan($reste)) {
            throw ValidationException::withMessages([$champ => 'La tranche dépasse le reste à facturer ('.$sit['reste_ht'].' HT).']);
        }
        return (string) $tranche->toScale(2);
    }

    /** @param list<array<string, mixed>> $lignes */
    private function observations(DevisCommercial025 $devis, string $libelle, int $rang, array $sit, string $trancheHt, string $trancheTva, array $lignes): string
    {
        $apres = BigDecimal::of($sit['reste_ht'])->minus($trancheHt)->toScale(2);
        $texte = sprintf("%s n°%d sur le devis %s (révision %d), accepté le %s par %s%s.\nTranche : %s HT (TVA %s). Déjà facturé avant : %s HT. Reste à facturer après : %s HT.\nLignes ponctuelles du devis :",
            $libelle, $rang, $devis->numero, $devis->revision, $devis->date_decision, $devis->signataire_client,
            $devis->reference_bon_commande ? ' — bon de commande '.$devis->reference_bon_commande : '',
            $trancheHt, $trancheTva, $sit['facture_ht'], (string) $apres);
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
```

### FILE: app/Http/Requests/RelancerDevis027Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\RelancesDevis027;
use App\Support\AccesDevis025;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RelancerDevis027Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesDevis025::ecrire($this->user());
    }

    public function rules(): array
    {
        return [
            'date_relance' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'canal' => ['required', Rule::in(array_keys(RelancesDevis027::CANAUX))],
            'note' => ['required', 'string', 'min:3', 'max:500'],
            'prochaine_relance' => ['nullable', 'date_format:Y-m-d', 'after:date_relance'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_relance.before_or_equal' => 'La date de relance ne peut pas être dans le futur.',
            'note.min' => 'Note obligatoire : ce qui a été dit ou convenu.',
            'prochaine_relance.after' => 'La prochaine relance doit suivre la relance.',
        ];
    }
}
```

### FILE: app/Http/Requests/FacturerDevis026Request.php | MODE: replace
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
            'mode' => ['nullable', Rule::in(['solde', 'pourcentage', 'montant'])],
            'pourcentage' => ['nullable', 'required_if:mode,pourcentage', 'regex:/^\d{1,2}([.,]\d{1,2})?$/'],
            'montant' => ['nullable', 'required_if:mode,montant', 'regex:/^\d{1,13}([.,]\d{1,2})?$/'],
            'client_id' => ['nullable', 'integer', Rule::exists('clients', 'id')->where('societe_id', $societe)],
            'creer_client' => ['nullable', 'boolean'],
            'client_code' => ['nullable', 'string', 'max:20'],
            'client_nom' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function messages(): array
    {
        return [
            'numero.unique' => 'Ce numéro de facture existe déjà.',
            'pourcentage.required_if' => 'Indiquez le pourcentage de l’acompte.',
            'pourcentage.regex' => 'Pourcentage invalide (2 décimales maximum).',
            'montant.required_if' => 'Indiquez le montant HT de la tranche.',
            'montant.regex' => 'Montant invalide (2 décimales maximum).',
        ];
    }
}
```

### FILE: app/Http/Controllers/FacturationDevis026Controller.php | MODE: replace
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
        $f = $request->validate(['statut' => ['nullable', Rule::in(['a_facturer', 'partiel', 'solde', 'facture'])]]);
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
        if (\Brick\Math\BigDecimal::of((string) $d->reste_ht)->isLessThanOrEqualTo(0)) {
            return redirect()->route('factures.devis.index')->withErrors(['devis' => 'Ce devis est entièrement facturé (dernière facture '.$d->facture_numero.').']);
        }
        $societe = SocieteActive::id($request->user());
        return view('devis026.facturer', [
            'devis' => $d, 'ponctuel' => $service->ponctuel($devis), 'situation' => $service->situation($devis), 'tranches' => $service->tranches($devis),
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

    public function relances(Request $request, \App\Services\RelancesDevis027 $relances): View
    {
        abort_unless(AccesDevis025::voir($request->user()), 403);
        $f = $request->validate(['categorie' => ['nullable', Rule::in(array_keys(\App\Services\RelancesDevis027::CATEGORIES))]]);
        $liste = $relances->liste($f['categorie'] ?? null)->paginate(25)->withQueryString();
        $comptes = \App\Services\RelancesDevis027::comptesParSociete(SocieteActive::id($request->user()))[SocieteActive::id($request->user())] ?? ['a_relancer' => 0, 'a_cloturer' => 0];
        return view('devis025.relances', [
            'devis' => $liste, 'categorie' => $f['categorie'] ?? null, 'comptes' => $comptes,
            'categories' => \App\Services\RelancesDevis027::CATEGORIES, 'canaux' => \App\Services\RelancesDevis027::CANAUX,
            'peutEcrire' => AccesDevis025::ecrire($request->user()),
        ]);
    }

    public function relancer(\App\Http\Requests\RelancerDevis027Request $request, int $devis, \App\Services\RelancesDevis027 $relances): RedirectResponse
    {
        $relances->enregistrer($request->user(), $devis, $request->validated());
        return redirect($request->input('retour') === 'liste' ? route('commercial.devis.relances') : route('commercial.devis.show', $devis))
            ->with('succes', 'Relance enregistrée.');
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
            'tranches' => $d->statut === 'accepte' ? app(\App\Services\FacturationDevis026::class)->tranches($devis) : [],
            'situation' => $d->statut === 'accepte' ? app(\App\Services\FacturationDevis026::class)->situation($devis) : null,
            'relances' => app(\App\Services\RelancesDevis027::class)->historique($devis),
            'canaux' => \App\Services\RelancesDevis027::CANAUX,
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
        Route::get('/relances', [Devis::class, 'relances'])->name('relances');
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
        Route::post('/{devis}/relancer', [Devis::class, 'relancer'])->whereNumber('devis')->name('relancer');
        Route::post('/{devis}/convertir', [Devis::class, 'convertir'])->whereNumber('devis')->name('convertir');
        Route::get('/{devis}/imprimer', [Devis::class, 'imprimer'])->whereNumber('devis')->name('imprimer');
    });
    Route::middleware('throttle:30,1')->prefix('groupe/pipeline')->name('pipeline025.')->group(function (): void {
        Route::get('/', [PipelineGroupe025Controller::class, 'index'])->name('index');
    });
});
```

### FILE: resources/views/devis025/relances.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Devis à relancer')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); $aujourdhui = now()->toDateString(); @endphp
<main class="d25-page">
    <div class="d25-entete"><h1>Devis à relancer</h1><a class="d25-bouton" href="{{ route('commercial.devis.index') }}">Tous les devis</a></div>
    <p class="d25-note">Liste calculée automatiquement : devis envoyés sans réponse depuis 5 jours, dont la validité approche (7 jours) ou vient d’expirer (moins de 30 jours), et relances dont la date prévue est atteinte. Après une relance, le devis réapparaît à la date choisie, ou 3 jours plus tard par défaut.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-kpis">
        <div><span>À relancer</span><strong>{{ $comptes['a_relancer'] }}</strong></div>
        <div><span>À clôturer</span><strong>{{ $comptes['a_cloturer'] }}</strong><small>envoyés, expirés depuis plus de 30 jours : à marquer refusés ou annulés</small></div>
    </section>
    <section class="d25-panel">
        <p class="d25-actions">
            <a class="d25-bouton" href="{{ route('commercial.devis.relances') }}">Tous</a>
            @foreach($categories as $code => $libelle)<a class="d25-bouton" href="{{ route('commercial.devis.relances', ['categorie' => $code]) }}">{{ $libelle }}</a>@endforeach
        </p>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Devis</th><th>Destinataire</th><th>Objet</th><th>Total HT</th><th>Validité</th><th>Relances</th><th>Priorité</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($devis as $d)
                @php
                    $cat = \App\Services\RelancesDevis027::categorie($d, $aujourdhui);
                    $email = $d->client_email ?: $d->prospect_email;
                    $sujet = 'Devis '.$d->numero.' — '.$d->objet;
                    $corps = "Bonjour,\n\nNous revenons vers vous au sujet de notre devis ".$d->numero." (".$d->objet."), valable jusqu’au ".$d->date_validite.".\nSouhaitez-vous que nous en reparlions ?\n\nCordialement";
                @endphp
                <tr>
                    <td><a href="{{ route('commercial.devis.show', $d->id) }}">{{ $d->numero }}</a></td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td><td>{{ $d->objet }}</td>
                    <td>{{ $m($d->total_ht) }}</td><td>{{ $d->date_validite }}</td>
                    <td>{{ $d->nb_relances }}@if($d->derniere_relance) <small>(dernière : {{ $d->derniere_relance }}, {{ $canaux[$d->dernier_canal] ?? '' }})</small>@endif @if($d->prochaine_relance)<br><small>prévue le {{ $d->prochaine_relance }}</small>@endif</td>
                    <td><span class="d25-statut d25-statut-{{ $cat === 'expire' ? 'expire' : ($cat === 'echeance' ? 'refuse' : 'envoye') }}">{{ $categories[$cat] }}</span></td>
                    <td>
                        @if($email)<a href="mailto:{{ $email }}?subject={{ rawurlencode($sujet) }}&amp;body={{ rawurlencode($corps) }}">Écrire</a>@endif
                        @if($peutEcrire)
                        <details><summary>Enregistrer une relance</summary>
                            <form method="POST" action="{{ route('commercial.devis.relancer', $d->id) }}" class="d25-bloc">@csrf
                                <input type="hidden" name="retour" value="liste">
                                <label>Date<input type="date" name="date_relance" value="{{ $aujourdhui }}" max="{{ $aujourdhui }}" required></label>
                                <label>Canal<select name="canal">@foreach($canaux as $code => $libelle)<option value="{{ $code }}">{{ $libelle }}</option>@endforeach</select></label>
                                <label>Note<input type="text" name="note" minlength="3" maxlength="500" required></label>
                                <label>Prochaine relance<input type="date" name="prochaine_relance"></label>
                                <button type="submit">Enregistrer</button>
                            </form>
                        </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">Aucun devis à relancer pour le moment.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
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
        @if(count($tranches) > 0)
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Nature</th><th>Facture</th><th>Date</th><th>HT</th><th>TVA</th></tr></thead>
            <tbody>
            @foreach($tranches as $t)
                <tr><td>{{ $t->rang }}</td><td>{{ ['acompte' => 'Acompte', 'intermediaire' => 'Intermédiaire', 'solde' => count($tranches) === 1 ? 'Facture complète' : 'Solde'][$t->nature] }}</td>
                    <td><a href="{{ route('factures.show', $t->facture_id) }}">facture {{ $t->numero }}</a></td><td>{{ $t->date_facture }}</td>
                    <td>{{ $m($t->montant_ht) }}</td><td>{{ $m($t->montant_tva) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
        @if(\Brick\Math\BigDecimal::of($situation['reste_ht'])->isGreaterThan(0))
            <p>Reste à facturer : <strong>{{ $m($situation['reste_ht']) }} HT</strong> sur {{ $m($situation['total_ht']) }} HT (déjà facturé {{ $m($situation['facture_ht']) }}).
            @if($peutFacturer)<a class="d25-bouton" href="{{ route('factures.devis.create', $devis->id) }}">{{ count($tranches) === 0 ? 'Créer la facture' : 'Facturer la suite' }}</a>@else Transmettre à la comptabilité pour facturation.@endif</p>
        @else
            <p>Entièrement facturé.</p>
        @endif
    </section>
    @endif

    @if(count($relances) > 0 || ($peutEcrire && $devis->statut === 'envoye'))
    <section class="d25-panel">
        <h2>Relances</h2>
        @if(count($relances) > 0)
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Date</th><th>Canal</th><th>Note</th><th>Prochaine relance</th><th>Par</th></tr></thead>
            <tbody>
            @foreach($relances as $r)
                <tr><td>{{ $r->date_relance }}</td><td>{{ $canaux[$r->canal] ?? $r->canal }}</td><td>{{ $r->note }}</td><td>{{ $r->prochaine_relance ?? '—' }}</td><td>{{ $r->auteur }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
        @if($peutEcrire && $devis->statut === 'envoye')
        <form method="POST" action="{{ route('commercial.devis.relancer', $devis->id) }}" class="d25-bloc">@csrf
            <h3>Enregistrer une relance</h3>
            <label>Date<input type="date" name="date_relance" value="{{ old('date_relance', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required></label>
            <label>Canal<select name="canal">@foreach($canaux as $code => $libelle)<option value="{{ $code }}" @selected(old('canal') === $code)>{{ $libelle }}</option>@endforeach</select></label>
            <label>Ce qui a été dit ou convenu<input type="text" name="note" minlength="3" maxlength="500" value="{{ old('note') }}" required></label>
            <label>Prochaine relance (facultatif)<input type="date" name="prochaine_relance" value="{{ old('prochaine_relance') }}"></label>
            <button type="submit">Enregistrer</button>
        </form>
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
        <div><span>À relancer</span><strong><a href="{{ route('commercial.devis.relances') }}">{{ $synthese['a_relancer'] }}</a></strong><small>@if($synthese['a_cloturer'] > 0)dont {{ $synthese['a_cloturer'] }} à clôturer (expirés depuis plus de 30 jours)@else voir la liste de relances @endif</small></div>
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
            <thead><tr><th>Société</th><th>Émis</th><th>En cours</th><th>Montant en cours HT</th><th>Acceptés</th><th>Refusés</th><th>Expirés</th><th>Taux</th><th>Signé HT</th><th>Récurrent / mois</th><th>Ponctuel à facturer HT</th><th>À relancer</th></tr></thead>
            <tbody>
            @forelse($synthese['lignes'] as $l)
                <tr><td>{{ $l['nom'] }} ({{ $l['code'] }})</td><td>{{ $l['envoyes'] }}</td><td>{{ $l['en_cours'] }}</td><td>{{ $m($l['montant_en_cours']) }}</td>
                    <td>{{ $l['acceptes'] }}</td><td>{{ $l['refuses'] }}</td><td>{{ $l['expires'] }}</td>
                    <td>{{ $l['taux'] === null ? '—' : $l['taux'].' %' }}</td><td>{{ $m($l['montant_signe']) }}</td><td>{{ $m($l['recurrent_mensuel_signe']) }}</td><td>{{ $m($l['a_facturer_ht']) }}</td><td>{{ $l['a_relancer'] }}@if($l['a_cloturer'] > 0) <small>(+{{ $l['a_cloturer'] }} à clôturer)</small>@endif</td></tr>
            @empty
                <tr><td colspan="12">Aucune société.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th>Groupe</th><th>{{ $synthese['total']['envoyes'] }}</th><th>{{ $synthese['total']['en_cours'] }}</th><th>{{ $m($synthese['total']['montant_en_cours']) }}</th>
                <th>{{ $synthese['total']['acceptes'] }}</th><th>{{ $synthese['total']['refuses'] }}</th><th>{{ $synthese['total']['expires'] }}</th>
                <th>{{ $synthese['total']['taux'] === null ? '—' : $synthese['total']['taux'].' %' }}</th><th>{{ $m($synthese['total']['montant_signe']) }}</th><th>{{ $m($synthese['total']['recurrent_mensuel_signe']) }}</th><th>{{ $m($synthese['total']['a_facturer_ht']) }}</th><th>{{ $synthese['total']['a_relancer'] }}</th></tr></tfoot>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: resources/views/devis026/liste.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('title', 'Devis à facturer')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Devis à facturer</h1>
    <p class="d25-note">Devis acceptés comportant des lignes ponctuelles (installation, matériel, prestation unique). Ils se facturent en une fois ou par tranches (acompte, tranches, solde). Les lignes récurrentes ne sont pas concernées : elles relèvent du contrat.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-panel">
        <form method="GET" action="{{ route('factures.devis.index') }}" class="d25-filtres">
            <label>Afficher
                <select name="statut">
                    <option value="a_facturer" @selected($statut === 'a_facturer')>Reste à facturer</option>
                    <option value="partiel" @selected($statut === 'partiel')>Facturés en partie</option>
                    <option value="solde" @selected($statut === 'solde')>Entièrement facturés</option>
                    <option value="facture" @selected($statut === 'facture')>Au moins une facture</option>
                    <option value="" @selected($statut === null)>Tous</option>
                </select></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Devis</th><th>Accepté le</th><th>Destinataire</th><th>Objet</th><th>Ponctuel HT</th><th>Déjà facturé HT</th><th>Reste HT</th><th>Dernière facture</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($devis as $d)
                @php $reste = \Brick\Math\BigDecimal::of((string) $d->reste_ht); @endphp
                <tr>
                    <td>{{ $d->numero }}</td><td>{{ $d->date_decision }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td><td>{{ $d->objet }}</td>
                    <td>{{ $m($d->ponctuel_ht) }}</td><td>{{ $m($d->facture_ht) }}@if($d->nb_tranches > 0) <small>({{ $d->nb_tranches }})</small>@endif</td><td>{{ $m($reste->toScale(2)) }}</td>
                    <td>@if($d->facture_id)<a href="{{ route('factures.show', $d->facture_id) }}">{{ $d->facture_numero }}</a>@else À facturer @endif</td>
                    @if($peutEcrire)<td>@if($reste->isGreaterThan(0))<a class="d25-bouton" href="{{ route('factures.devis.create', $d->id) }}">{{ $d->nb_tranches > 0 ? 'Facturer la suite' : 'Facturer' }}</a>@endif</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 9 : 8 }}">Aucun devis dans cette liste.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
```

### FILE: resources/views/devis026/facturer.blade.php | MODE: replace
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
        <p class="d25-note">Les lignes récurrentes ne sont pas facturées ici (contrat). La TVA de chaque tranche est répartie sur le cumul facturé : la somme des factures égale exactement le total du devis.</p>
        <p>Déjà facturé : <strong>{{ $m($situation['facture_ht']) }} HT</strong> — reste à facturer : <strong>{{ $m($situation['reste_ht']) }} HT</strong> (TVA {{ $m($situation['reste_tva']) }}).</p>
        @if(count($tranches) > 0)
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Nature</th><th>Facture</th><th>Date</th><th>HT</th><th>TVA</th></tr></thead>
            <tbody>@foreach($tranches as $t)<tr><td>{{ $t->rang }}</td><td>{{ ['acompte' => 'Acompte', 'intermediaire' => 'Intermédiaire', 'solde' => 'Solde'][$t->nature] }}</td><td><a href="{{ route('factures.show', $t->facture_id) }}">{{ $t->numero }}</a></td><td>{{ $t->date_facture }}</td><td>{{ $m($t->montant_ht) }}</td><td>{{ $m($t->montant_tva) }}</td></tr>@endforeach</tbody>
        </table></div>
        @endif
    </section>
    <form method="POST" action="{{ route('factures.devis.store', $devis->id) }}" class="d25-form">
        @csrf
        <section class="d25-panel">
            <h2>Que facturer ?</h2>
            @php $mode = old('mode', 'solde'); @endphp
            <label class="d25-case"><input type="radio" name="mode" value="solde" @checked($mode === 'solde')> Tout le reste ({{ $m($situation['reste_ht']) }} HT) — facture complète ou solde</label>
            <label class="d25-case"><input type="radio" name="mode" value="pourcentage" @checked($mode === 'pourcentage')> Un acompte en pourcentage du total ponctuel
                <input type="text" inputmode="decimal" name="pourcentage" value="{{ old('pourcentage') }}" size="6" placeholder="30" aria-label="Pourcentage de l’acompte"> %</label>
            <label class="d25-case"><input type="radio" name="mode" value="montant" @checked($mode === 'montant')> Un montant HT
                <input type="text" inputmode="decimal" name="montant" value="{{ old('montant') }}" size="12" placeholder="100000.00" aria-label="Montant HT de la tranche"></label>
        </section>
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

### FILE: apply_nav_027.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute au menu Gestion commerciale le lien « Relances de devis ». Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'commercial.devis.relances')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, "route('commercial.devis.index')")) {
        $sortie[] = "            @if(\\App\\Support\\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href=\"{{ route('commercial.devis.relances') }}\" @if(request()->routeIs('commercial.devis.relances')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Relances de devis</span></a> @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (livraison 025 requise) : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav027_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Unit/DevisCommerciaux025UnitTest.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Models\DevisCommercial025;
use App\Support\CalculDevis025 as C;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class DevisCommerciaux025UnitTest extends TestCase
{
    public function test_ligne_calcule_remise_et_tva_en_decimal_exact(): void
    {
        self::assertSame(['ht' => '270.00', 'tva' => '54.00'], C::ligne('3', '100.00', '10', '0.2000'));
        self::assertSame(['ht' => '99.99', 'tva' => '20.00'], C::ligne('3', '33.33', '0', '0.2000'));
        self::assertSame(['ht' => '0.00', 'tva' => '0.00'], C::ligne('5', '40.00', '100', '0.2000'), 'remise de 100 %');
        self::assertSame(['ht' => '12.50', 'tva' => '0.00'], C::ligne('0.50', '25.00', '0', '0'), 'quantité décimale, sans TVA');
    }

    public function test_arrondis_au_demi_superieur_au_centime(): void
    {
        self::assertSame('0.03', C::ligne('1', '0.05', '50', '0')['ht'], '0,025 → 0,03');
        self::assertSame('66.66', C::ligne('3', '33.33', '33.33', '0')['ht']);
        self::assertSame('0.02', C::ligne('1', '0.03', '0', '0.5000')['tva'], '0,015 → 0,02');
        self::assertSame('0.01', C::ligne('1', '0.07', '0', '0.2000')['tva'], '0,014 → 0,01');
    }

    public function test_totaux_somment_les_lignes_arrondies(): void
    {
        $t = C::totaux([['ht' => '180000.00', 'tva' => '36000.00'], ['ht' => '30000.00', 'tva' => '6000.00']]);
        self::assertSame(['ht' => '210000.00', 'tva' => '42000.00', 'ttc' => '252000.00'], $t);
        self::assertSame(['ht' => '0.00', 'tva' => '0.00', 'ttc' => '0.00'], C::totaux([]));
        $cumul = C::totaux(array_fill(0, 3, ['ht' => '0.10', 'tva' => '0.02']));
        self::assertSame('0.30', $cumul['ht'], 'pas de dérive de flottant');
    }

    public function test_montant_par_periode_ramene_chaque_ligne_recurrente_a_la_periode_du_contrat(): void
    {
        $l = [
            ['frequence' => 'mensuel', 'total_ht' => '30000.00'],
            ['frequence' => 'annuel', 'total_ht' => '120000.00'],
            ['frequence' => 'ponctuel', 'total_ht' => '50000.00'],
        ];
        self::assertSame('40000.00', C::montantParPeriode($l, 'mensuel'));
        self::assertSame('120000.00', C::montantParPeriode($l, 'trimestriel'));
        self::assertSame('240000.00', C::montantParPeriode($l, 'semestriel'));
        self::assertSame('480000.00', C::montantParPeriode($l, 'annuel'));
        self::assertSame('8.33', C::montantParPeriode([['frequence' => 'annuel', 'total_ht' => '100.00']], 'mensuel'));
        self::assertSame('25.00', C::montantParPeriode([['frequence' => 'annuel', 'total_ht' => '100.00']], 'trimestriel'));
        self::assertSame('0.00', C::montantParPeriode([['frequence' => 'ponctuel', 'total_ht' => '10.00']], 'mensuel'));
    }

    public function test_periodicite_inconnue_est_refusee(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        C::montantParPeriode([], 'hebdomadaire');
    }

    public function test_ponctuel_recurrent_et_periodicite_suggeree(): void
    {
        $l = [['frequence' => 'mensuel', 'total_ht' => '10.00'], ['frequence' => 'mensuel', 'total_ht' => '5.00'],
            ['frequence' => 'annuel', 'total_ht' => '100.00'], ['frequence' => 'ponctuel', 'total_ht' => '7.50']];
        self::assertSame('7.50', C::totalPonctuel($l));
        self::assertTrue(C::aRecurrent($l));
        self::assertSame('mensuel', C::periodiciteSuggeree($l));
        $seul = [['frequence' => 'ponctuel', 'total_ht' => '1.00']];
        self::assertFalse(C::aRecurrent($seul));
        self::assertSame('mensuel', C::periodiciteSuggeree($seul));
        self::assertSame('annuel', C::periodiciteSuggeree([['frequence' => 'annuel', 'total_ht' => '1.00']]));
    }

    public function test_statut_effectif_deduit_lexpiration_sans_ecriture(): void
    {
        $d = new DevisCommercial025();
        $d->statut = 'envoye';
        $d->date_validite = '2026-11-02';
        self::assertSame('expire', $d->statutEffectif('2026-11-03'));
        self::assertSame('envoye', $d->statutEffectif('2026-11-02'), 'valable jusqu’au dernier jour inclus');
        self::assertSame('envoye', $d->statutEffectif('2026-10-01'));
        foreach (['brouillon', 'accepte', 'refuse', 'annule'] as $s) {
            $d->statut = $s;
            self::assertSame($s, $d->statutEffectif('2099-01-01'), $s);
        }
    }

    public function test_vues_compilent_et_nont_aucune_sortie_non_echappee(): void
    {
        $dossier = dirname(__DIR__, 2).'/resources/views/devis025';
        $fichiers = glob($dossier.'/*.blade.php');
        self::assertCount(7, $fichiers);
        foreach ($fichiers as $f) {
            $source = (string) file_get_contents($f);
            self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE), basename($f));
            self::assertStringNotContainsString('{!!', $source, basename($f));
        }
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_025.php');
        self::assertStringContainsString("str_contains(\$contenu, 'commercial.devis.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_025.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
    }
}
```

### FILE: tests/Feature/FacturationDevis026FeatureTest.php | MODE: replace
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
        self::assertStringStartsWith('Facture — devis '.$d->numero, (string) $f->type_service);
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

### FILE: tests/Unit/TranchesEtRelances027UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RelancesDevis027;
use App\Support\CalculTranche027 as T;
use Brick\Math\BigDecimal;
use Tests\TestCase;

final class TranchesEtRelances027UnitTest extends TestCase
{
    public function test_acompte_en_pourcentage_arrondi_au_centime_demi_superieur(): void
    {
        self::assertSame('69000.00', T::htDepuisPourcentage('230000.00', '30'));
        self::assertSame('33.33', T::htDepuisPourcentage('100.00', '33.33'));
        self::assertSame('0.03', T::htDepuisPourcentage('0.05', '50'), '0,025 → 0,03');
        self::assertSame('125.00', T::htDepuisPourcentage('999.99', '12.5'), '124,99875 → 125,00');
    }

    public function test_tva_de_tranche_repartie_sur_le_cumul(): void
    {
        self::assertSame('10800.00', T::tva('230000.00', '36000.00', '69000.00', '0.00'));
        self::assertSame('25200.00', T::tva('230000.00', '36000.00', '230000.00', '10800.00'), 'le solde rétablit exactement le total');
        self::assertSame('20.00', T::tva('100.00', '20.00', '100.00', '0.00'), 'facture unique = TVA totale');
        self::assertSame('0.00', T::tva('100.00', '20.00', '50.00', '15.00'), 'jamais négative');
        self::assertSame('0.00', T::tva('100.00', '0.00', '40.00', '0.00'), 'devis sans TVA');
    }

    public function test_trois_tranches_somment_exactement_au_total_de_tva(): void
    {
        $tva1 = T::tva('100.00', '20.00', '33.33', '0.00');
        $tva2 = T::tva('100.00', '20.00', '66.66', $tva1);
        $tva3 = T::tva('100.00', '20.00', '100.00', (string) BigDecimal::of($tva1)->plus($tva2));
        self::assertSame(['6.67', '6.66', '6.67'], [$tva1, $tva2, $tva3]);
        self::assertSame('20.00', (string) BigDecimal::of($tva1)->plus($tva2)->plus($tva3)->toScale(2));
    }

    public function test_aucune_derive_darrondi_sur_des_decoupages_aleatoires(): void
    {
        mt_srand(2027);
        for ($essai = 0; $essai < 300; $essai++) {
            $totalHt = (string) BigDecimal::of((string) mt_rand(1000, 99999999))->dividedBy('100', 2);
            $totalTva = (string) BigDecimal::of($totalHt)->multipliedBy(['0', '0.05', '0.2', '0.205'][mt_rand(0, 3)])->toScale(2, \Brick\Math\RoundingMode::HalfUp);
            $nb = mt_rand(1, 6);
            $facteHt = BigDecimal::zero()->toScale(2);
            $facteTva = BigDecimal::zero()->toScale(2);
            for ($k = 1; $k <= $nb; $k++) {
                $reste = BigDecimal::of($totalHt)->minus($facteHt);
                $tranche = $k === $nb || $reste->isLessThanOrEqualTo('0.01')
                    ? $reste : BigDecimal::of(T::htDepuisPourcentage((string) $reste, (string) mt_rand(5, 90)));
                if ($tranche->isLessThanOrEqualTo(0)) {
                    continue;
                }
                $facteHt = $facteHt->plus($tranche);
                $tva = T::tva($totalHt, $totalTva, (string) $facteHt, (string) $facteTva);
                self::assertFalse(BigDecimal::of($tva)->isNegative(), "tranche négative ($essai/$k)");
                $facteTva = $facteTva->plus($tva);
            }
            self::assertSame($totalHt, (string) $facteHt->toScale(2), "HT ($essai)");
            self::assertSame($totalTva, (string) $facteTva->toScale(2), "TVA ($essai) : $totalHt / $totalTva");
        }
    }

    public function test_nature_de_la_tranche(): void
    {
        self::assertSame('solde', T::nature('100.00', '100.00', 1));
        self::assertSame('solde', T::nature('40.00', '40.00', 3));
        self::assertSame('acompte', T::nature('100.00', '30.00', 1));
        self::assertSame('intermediaire', T::nature('70.00', '30.00', 2));
        self::assertSame(12, T::MAX_TRANCHES);
    }

    public function test_categorie_de_relance_et_priorite(): void
    {
        $auj = '2026-11-10';
        $l = static fn (string $validite, ?string $prochaine = null): object => (object) ['date_validite' => $validite, 'prochaine_relance' => $prochaine];
        self::assertSame('expire', RelancesDevis027::categorie($l('2026-11-09'), $auj));
        self::assertSame('echeance', RelancesDevis027::categorie($l('2026-11-10'), $auj));
        self::assertSame('echeance', RelancesDevis027::categorie($l('2026-11-17'), $auj), 'validité dans 7 jours : encore « proche »');
        self::assertSame('rappel', RelancesDevis027::categorie($l('2026-11-18', '2026-11-10'), $auj));
        self::assertSame('rappel', RelancesDevis027::categorie($l('2026-12-30', '2026-11-01'), $auj));
        self::assertSame('sans_reponse', RelancesDevis027::categorie($l('2026-11-18'), $auj));
        self::assertSame('sans_reponse', RelancesDevis027::categorie($l('2026-11-18', '2026-11-12'), $auj), 'rappel pas encore échu');
        self::assertSame('expire', RelancesDevis027::categorie($l('2026-11-09', '2026-11-01'), $auj), 'l’expiration prime sur le rappel');
    }

    public function test_constantes_de_la_regle_de_relance(): void
    {
        self::assertSame([5, 7, 3, 30], [RelancesDevis027::SANS_REPONSE_JOURS, RelancesDevis027::ECHEANCE_JOURS, RelancesDevis027::PAUSE_JOURS, RelancesDevis027::CLOTURE_JOURS]);
        self::assertSame(['telephone', 'email', 'visite', 'whatsapp', 'autre'], array_keys(RelancesDevis027::CANAUX));
        self::assertSame(['echeance', 'rappel', 'expire', 'sans_reponse'], array_keys(RelancesDevis027::CATEGORIES));
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $nav = (string) file_get_contents(dirname(__DIR__, 2).'/apply_nav_027.php');
        self::assertStringContainsString("str_contains(\$contenu, 'commercial.devis.relances')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
    }
}
```

### FILE: tests/Feature/TranchesFacturation027FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\CreerPieceComptable;
use App\Models\ContratClient;
use App\Models\DevisCommercial025;
use App\Models\Facture;
use App\Services\FacturationDevis026;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class TranchesFacturation027FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private FacturationDevis026 $fact;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('027');
        $this->fact = app(FacturationDevis026::class);
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    private function saisie(array $sur = []): array
    {
        static $n = 0;
        return $sur + ['numero' => 'FA-T-'.(++$n).'-'.bin2hex(random_bytes(3)), 'date_facture' => now()->toDateString(), 'delai_jours' => 30];
    }

    /** Ponctuel : 230 000 HT dont 36 000 de TVA ; récurrent : 30 000 par mois. */
    private function devisMixte(): DevisCommercial025
    {
        $client = $this->client($this->a, 'C'.bin2hex(random_bytes(5)), 'Hôtel Soleil');
        return $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $client]), $this->lignesMixtes());
    }

    private function link(int $facture): object
    {
        return DB::table('facturations_devis_026')->where('facture_id', $facture)->first();
    }

    private function somme(array $factures, string $champ): string
    {
        $t = BigDecimal::zero()->toScale(2);
        foreach ($factures as $f) {
            $t = $t->plus(Facture::query()->findOrFail($f->id)->{$champ});
        }
        return (string) $t;
    }

    // ---------------------------------------------------------------- acomptes et solde

    public function test_acompte_de_30_pour_cent_puis_solde(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f1 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '30']));
        $f1 = Facture::query()->findOrFail($f1->id);
        self::assertSame(['69000.00', '10800.00'], [$f1->montant_ht, $f1->tva]);
        self::assertSame(['acompte', 1], [$this->link((int) $f1->id)->nature, (int) $this->link((int) $f1->id)->rang]);
        self::assertStringStartsWith('Acompte — devis '.$d->numero, (string) $f1->type_service);
        $sit = $this->fact->situation((int) $d->id);
        self::assertSame(['69000.00', '161000.00', 1], [$sit['facture_ht'], $sit['reste_ht'], $sit['nb']]);
        self::assertSame([1, 1, 0, 1], [$this->fact->requete('a_facturer')->count(), $this->fact->requete('partiel')->count(),
            $this->fact->requete('solde')->count(), $this->fact->requete('facture')->count()]);
        $s = $this->svc->synthese((int) date('Y'));
        self::assertSame([1, '161000.00'], [$s['a_facturer'], $s['a_facturer_ht']], 'l’indicateur ne compte que le reste à facturer');

        $f2 = Facture::query()->findOrFail($this->fact->facturer($this->comptable, (int) $d->id, $this->saisie())->id);
        self::assertSame(['161000.00', '25200.00'], [$f2->montant_ht, $f2->tva]);
        self::assertSame(['solde', 2], [$this->link((int) $f2->id)->nature, (int) $this->link((int) $f2->id)->rang]);
        self::assertStringStartsWith('Solde — devis '.$d->numero, (string) $f2->type_service);
        self::assertSame(['230000.00', '36000.00'], [$this->somme([$f1, $f2], 'montant_ht'), $this->somme([$f1, $f2], 'tva')], 'les factures égalent exactement le devis');
        self::assertSame([0, 0, 1], [$this->fact->requete('a_facturer')->count(), $this->fact->requete('partiel')->count(), $this->fact->requete('solde')->count()]);
        self::assertSame([0, '0.00'], [$this->svc->synthese((int) date('Y'))['a_facturer'], $this->svc->synthese((int) date('Y'))['a_facturer_ht']]);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'devis', 'devis entièrement facturé');
        self::assertSame(2, DB::table('facturations_devis_026')->where('devis_id', $d->id)->count());
        self::assertSame((int) $f2->id, (int) $this->fact->factureDe((int) $d->id)->id, 'la « dernière facture » est le solde');
    }

    public function test_tranches_intermediaires_avec_tva_repartie_sur_le_cumul(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f1 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '50000.00']));
        $f2 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '20']));
        $f3 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie());
        $lignes = array_map(fn ($f) => Facture::query()->findOrFail($f->id), [$f1, $f2, $f3]);
        self::assertSame(['50000.00', '46000.00', '134000.00'], array_map(static fn ($f) => $f->montant_ht, $lignes));
        self::assertSame(['7826.09', '7200.00', '20973.91'], array_map(static fn ($f) => $f->tva, $lignes), 'TVA arrondie sur le cumul, solde = reste exact');
        self::assertSame(['acompte', 'intermediaire', 'solde'], array_map(fn ($f) => $this->link((int) $f->id)->nature, $lignes));
        self::assertSame(['230000.00', '36000.00'], [$this->somme($lignes, 'montant_ht'), $this->somme($lignes, 'tva')]);
        self::assertStringContainsString('Reste à facturer après : 134000.00 HT', (string) $lignes[1]->observations);
        self::assertStringContainsString('Déjà facturé avant : 50000.00 HT', (string) $lignes[1]->observations);
        self::assertStringContainsString('Installation', (string) $lignes[0]->observations);
    }

    public function test_un_pourcentage_qui_epuise_le_reste_devient_le_solde(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '30']));
        $f2 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '70']));
        self::assertSame(['solde', '161000.00'], [$this->link((int) $f2->id)->nature, Facture::query()->findOrFail($f2->id)->montant_ht]);
        self::assertSame(1, $this->fact->requete('solde')->count());
    }

    public function test_validations_des_tranches(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f = fn (array $sur) => fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie($sur));
        foreach (['0', '100', '101', 'abc', '12.345', ''] as $mauvais) {
            $this->refus($f(['mode' => 'pourcentage', 'pourcentage' => $mauvais]), 'pourcentage', 'pourcentage « '.$mauvais.' »');
        }
        foreach (['0', '-5', 'abc', '10.005', '', '230000.01'] as $mauvais) {
            $this->refus($f(['mode' => 'montant', 'montant' => $mauvais]), 'montant', 'montant « '.$mauvais.' »');
        }
        $this->refus($f(['mode' => 'inconnu']), 'mode', 'mode inconnu');
        self::assertSame(0, Facture::query()->count(), 'aucune facture après les refus');

        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '69000.00']));
        $this->refus($f(['mode' => 'montant', 'montant' => '161000.01']), 'montant', 'au-delà du reste');
        $this->refus($f(['mode' => 'pourcentage', 'pourcentage' => '80']), 'pourcentage', '80 % du total dépasse le reste');
        self::assertSame(1, Facture::query()->count());
    }

    public function test_douze_tranches_au_maximum(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        for ($i = 1; $i <= 12; $i++) {
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '1.00']));
        }
        self::assertSame(12, DB::table('facturations_devis_026')->where('devis_id', $d->id)->count());
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'devis', 'treizième tranche');
        self::assertSame(12, Facture::query()->count());
    }

    public function test_une_tranche_ne_precede_ni_lacceptation_ni_la_tranche_precedente(): void
    {
        $d = $this->devisMixte();
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(6)->toDateString(), 'date_decision' => now()->subDays(5)->toDateString()]);
        $this->connecter($this->comptable, $this->a);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(6)->toDateString(), 'mode' => 'montant', 'montant' => '10.00'])), 'date_facture', 'avant l’acceptation');
        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(2)->toDateString(), 'mode' => 'montant', 'montant' => '10.00']));
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(3)->toDateString(), 'mode' => 'montant', 'montant' => '10.00'])), 'date_facture', 'avant la tranche précédente');
        $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['date_facture' => now()->subDays(2)->toDateString(), 'mode' => 'montant', 'montant' => '10.00']));
        self::assertSame(2, Facture::query()->count());
    }

    public function test_un_lien_de_la_livraison_026_vaut_facture_complete_et_solde(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $facture = app(CreerPieceComptable::class)->facture(['numero' => 'FA-LEGACY', 'date_facture' => now()->toDateString(), 'client_id' => (int) $d->client_id,
            'type_service' => 'Devis '.$d->numero, 'montant_ht' => '230000.00', 'tva' => '36000.00', 'delai_jours' => 30, 'origine' => 'facture']);
        DB::table('facturations_devis_026')->insert(['societe_id' => $this->a, 'devis_id' => $d->id, 'facture_id' => $facture->id, 'montant_ht' => '230000.00', 'montant_tva' => '36000.00']);
        $lien = DB::table('facturations_devis_026')->where('devis_id', $d->id)->first();
        self::assertSame(['solde', 1], [$lien->nature, (int) $lien->rang], 'valeurs par défaut de la migration 027');
        self::assertSame([0, 0, 1], [$this->fact->requete('a_facturer')->count(), $this->fact->requete('partiel')->count(), $this->fact->requete('solde')->count()]);
        $this->refus(fn () => $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()), 'devis', 'déjà entièrement facturé');
        self::assertSame('0.00', $this->fact->situation((int) $d->id)['reste_ht']);
    }

    public function test_contrat_et_tranches_se_partagent_le_devis_sans_chevauchement(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->commercial, $this->a);
        $contrat = $this->svc->convertir($this->commercial, (int) $d->id, ['periodicite' => 'mensuel', 'date_debut' => now()->toDateString()]);
        $this->connecter($this->comptable, $this->a);
        $factures = [
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'pourcentage', 'pourcentage' => '40'])),
            $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie()),
        ];
        self::assertSame('30000.00', ContratClient::query()->findOrFail($contrat->id)->montant_ht_previsionnel);
        self::assertSame($d->fresh()->total_ht, (string) BigDecimal::of($this->somme($factures, 'montant_ht'))->plus('30000.00')->toScale(2),
            'tranches (ponctuel) + une période mensuelle (récurrent) = total HT du devis');
    }

    public function test_contraintes_sql_des_tranches(): void
    {
        $d = $this->devisMixte();
        $this->connecter($this->comptable, $this->a);
        $f1 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '1000.00']));
        $f2 = $this->fact->facturer($this->comptable, (int) $d->id, $this->saisie(['mode' => 'montant', 'montant' => '1000.00']));
        $f3 = app(CreerPieceComptable::class)->facture(['numero' => 'FA-X3', 'date_facture' => now()->toDateString(), 'client_id' => (int) $d->client_id,
            'type_service' => 'x', 'montant_ht' => '10.00', 'tva' => '2.00', 'delai_jours' => 30, 'origine' => 'facture']);
        $base = ['societe_id' => $this->a, 'devis_id' => $d->id, 'facture_id' => $f3->id, 'montant_ht' => '10.00', 'montant_tva' => '2.00', 'nature' => 'intermediaire'];
        foreach (['rang déjà pris pour ce devis' => array_merge($base, ['rang' => 2]), 'rang nul' => array_merge($base, ['rang' => 0])] as $cas => $ligne) {
            try {
                DB::table('facturations_devis_026')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
        DB::table('facturations_devis_026')->insert(array_merge($base, ['rang' => 3]));
        self::assertSame(3, DB::table('facturations_devis_026')->where('devis_id', $d->id)->count());
        self::assertSame([(int) $f1->id, (int) $f2->id], DB::table('facturations_devis_026')->where('devis_id', $d->id)->whereIn('rang', [1, 2])->orderBy('rang')->pluck('facture_id')->map(fn ($v) => (int) $v)->all());
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_acompte_puis_solde(): void
    {
        $d = $this->devisMixte();
        $base = '/facturation/devis/'.$d->id;
        $this->http($this->comptable, $this->a)->get($base.'/nouvelle')->assertOk()->assertSee('Que facturer')->assertSee('Déjà facturé')->assertSee('230');
        $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-0', 'date_facture' => now()->toDateString(), 'mode' => 'pourcentage'])->assertSessionHasErrors('pourcentage');
        $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-0', 'date_facture' => now()->toDateString(), 'mode' => 'montant', 'montant' => '999999999'])->assertSessionHasErrors('montant');
        self::assertSame(0, Facture::query()->count());

        $rep = $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-1', 'date_facture' => now()->toDateString(), 'mode' => 'pourcentage', 'pourcentage' => '30']);
        $f1 = Facture::query()->where('numero', 'FA-H-1')->firstOrFail();
        $rep->assertRedirect('/factures/'.$f1->id);
        self::assertSame(['69000.00', '10800.00'], [$f1->montant_ht, $f1->tva]);
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()
            ->assertSee('Acompte')->assertSee('facture FA-H-1')->assertSee('Reste à facturer')->assertSee('Facturer la suite');
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=partiel')->assertOk()->assertSee($d->numero);
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=solde')->assertOk()->assertDontSee($d->numero);
        $this->http($this->comptable, $this->a)->get($base.'/nouvelle')->assertOk()->assertSee('FA-H-1');

        $this->http($this->comptable, $this->a)->post($base, ['numero' => 'FA-H-2', 'date_facture' => now()->toDateString(), 'mode' => 'solde'])->assertRedirect();
        $f2 = Facture::query()->where('numero', 'FA-H-2')->firstOrFail();
        self::assertSame(['161000.00', '25200.00'], [$f2->montant_ht, $f2->tva]);
        $this->http($this->comptable, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Entièrement facturé')->assertSee('Solde')->assertDontSee('Facturer la suite');
        $this->http($this->comptable, $this->a)->get($base.'/nouvelle')->assertRedirect('/facturation/devis');
        $this->http($this->comptable, $this->a)->get('/facturation/devis?statut=solde')->assertOk()->assertSee($d->numero);
        $this->http($this->commercial, $this->a)->post($base, ['numero' => 'FA-H-3', 'date_facture' => now()->toDateString()])->assertForbidden();
    }
}
```

### FILE: tests/Feature/RelancesDevis027FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DevisCommercial025;
use App\Services\RelancesDevis027;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\FixturesCommercial026;
use Tests\TestCase;

final class RelancesDevis027FeatureTest extends TestCase
{
    use FixturesCommercial026;

    private RelancesDevis027 $rel;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerBase('027');
        if (! Schema::hasTable('relances_devis_027')) {
            throw new \LogicException('Migration manquante dans fortitude_test : relances_devis_027');
        }
        $this->rel = app(RelancesDevis027::class);
        $this->client = $this->client($this->a, 'CLI1', 'Hôtel Soleil');
    }

    protected function tearDown(): void
    {
        $this->terminerBase();
        parent::tearDown();
    }

    /** Devis envoyé il y a $envoiIl jours, valable encore $validiteDans jours (négatif = expiré). */
    private function envoye(string $objet, int $envoiIl, int $validiteDans, ?int $societe = null, $acteur = null): DevisCommercial025
    {
        $societe ??= $this->a;
        $acteur ??= $this->commercial;
        $this->connecter($acteur, $societe);
        $d = $this->svc->creer($acteur, $this->donnees(['client_id' => $societe === $this->a ? $this->client : $this->client($societe, 'CLB1'), 'objet' => $objet]),
            [$this->ligne('Prestation', 'ponctuel', '1', '10000.00')]);
        $this->svc->envoyer($acteur, (int) $d->id);
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update([
            'date_devis' => now()->subDays($envoiIl + 1)->toDateString(), 'date_envoi' => now()->subDays($envoiIl)->toDateString(),
            'date_validite' => now()->addDays($validiteDans)->toDateString(), 'annee' => (int) now()->subDays($envoiIl + 1)->format('Y')]);
        return $d->fresh();
    }

    /** @return list<int> */
    private function ids(?string $categorie = null): array
    {
        return array_map(static fn ($d) => (int) $d->id, $this->rel->liste($categorie)->get()->all());
    }

    private function relancer(DevisCommercial025 $d, array $sur = []): void
    {
        $this->connecter($this->commercial, $this->a);
        $this->rel->enregistrer($this->commercial, (int) $d->id, $sur + ['date_relance' => now()->toDateString(), 'canal' => 'telephone', 'note' => 'Appel au client, à rappeler']);
    }

    // ---------------------------------------------------------------- la règle

    public function test_regle_de_selection_des_devis_a_relancer(): void
    {
        $recent = $this->envoye('Envoyé aujourd’hui', 0, 30);
        $silence = $this->envoye('Sans réponse depuis 5 jours', 5, 30);
        $quatreJours = $this->envoye('Envoyé il y a 4 jours', 4, 30);
        $proche = $this->envoye('Validité dans 7 jours', 2, 7);
        $pasEncore = $this->envoye('Validité dans 8 jours', 2, 8);
        $expire = $this->envoye('Expiré hier', 10, -1);
        $limite = $this->envoye('Expiré depuis 30 jours', 40, -30);
        $ancien = $this->envoye('Expiré depuis 31 jours', 40, -31);
        $this->connecter($this->commercial, $this->a);
        $accepte = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('X', 'ponctuel', '1', '100.00')]);
        $brouillon = $accepte;
        $refuse = $this->envoye('Refusé', 10, 20);
        $this->svc->refuser($this->commercial, (int) $refuse->id, 'Budget insuffisant', false);

        $attendus = [(int) $silence->id, (int) $proche->id, (int) $expire->id, (int) $limite->id];
        $ids = $this->ids();
        sort($ids);
        sort($attendus);
        self::assertSame($attendus, $ids, 'seuls les devis envoyés sans réponse, à échéance proche ou récemment expirés');
        foreach ([$recent, $quatreJours, $pasEncore, $ancien, $brouillon, $refuse] as $absent) {
            self::assertNotContains((int) $absent->id, $ids, $absent->objet);
        }
        $c = RelancesDevis027::comptesParSociete($this->a)[$this->a];
        self::assertSame([4, 1], [$c['a_relancer'], $c['a_cloturer']], 'le devis expiré depuis plus de 30 jours est à clôturer');
        $s = $this->svc->synthese((int) date('Y'));
        self::assertSame([4, 1], [$s['a_relancer'], $s['a_cloturer']]);
    }

    public function test_priorites_categories_et_filtres(): void
    {
        $silence = $this->envoye('Sans réponse', 6, 40);
        $proche = $this->envoye('Validité proche', 2, 3);
        $expire = $this->envoye('Expiré', 12, -4);
        $rappel = $this->envoye('Rappel prévu', 8, 40);
        $this->relancer($rappel, ['date_relance' => now()->subDays(4)->toDateString(), 'prochaine_relance' => now()->toDateString()]);
        self::assertSame([(int) $proche->id, (int) $rappel->id, (int) $expire->id, (int) $silence->id], $this->ids(), 'validité proche, rappel prévu, expiré, sans réponse');
        self::assertSame([(int) $proche->id], $this->ids('echeance'));
        self::assertSame([(int) $rappel->id], $this->ids('rappel'));
        self::assertSame([(int) $expire->id], $this->ids('expire'));
        self::assertSame([(int) $silence->id], $this->ids('sans_reponse'));
        $categories = array_map(static fn ($d) => RelancesDevis027::categorie($d), $this->rel->liste()->get()->all());
        self::assertSame(['echeance', 'rappel', 'expire', 'sans_reponse'], $categories);
    }

    public function test_apres_une_relance_le_devis_reapparait_a_la_date_prevue_ou_trois_jours_plus_tard(): void
    {
        $d = $this->envoye('Devis suivi', 6, 40);
        self::assertContains((int) $d->id, $this->ids());
        $this->relancer($d);
        self::assertNotContains((int) $d->id, $this->ids(), 'relancé aujourd’hui : en pause');
        $relance = fn (array $maj) => DB::table('relances_devis_027')->where('devis_id', $d->id)->update($maj);
        $relance(['date_relance' => now()->subDays(2)->toDateString()]);
        self::assertNotContains((int) $d->id, $this->ids(), 'relancé il y a 2 jours : encore en pause');
        $relance(['date_relance' => now()->subDays(3)->toDateString()]);
        self::assertContains((int) $d->id, $this->ids(), 'relancé il y a 3 jours : à relancer à nouveau');

        $relance(['date_relance' => now()->subDays(6)->toDateString(), 'prochaine_relance' => now()->addDays(4)->toDateString()]);
        self::assertNotContains((int) $d->id, $this->ids(), 'date de rappel dans 4 jours : masqué même après 6 jours');
        $relance(['prochaine_relance' => now()->addDay()->toDateString()]);
        self::assertNotContains((int) $d->id, $this->ids());
        $relance(['prochaine_relance' => now()->toDateString()]);
        self::assertSame([(int) $d->id], $this->ids('rappel'), 'rappel échu aujourd’hui');
    }

    public function test_un_devis_en_echeance_proche_suit_la_meme_pause(): void
    {
        $d = $this->envoye('Échéance proche', 2, 3);
        self::assertContains((int) $d->id, $this->ids());
        $this->relancer($d);
        self::assertNotContains((int) $d->id, $this->ids());
        DB::table('relances_devis_027')->where('devis_id', $d->id)->update(['date_relance' => now()->subDays(3)->toDateString()]);
        self::assertSame([(int) $d->id], $this->ids('echeance'));
    }

    public function test_une_decision_retire_le_devis_de_la_liste_et_lexpire_ancien_passe_a_cloturer(): void
    {
        $a = $this->envoye('À accepter', 6, 40);
        $b = $this->envoye('À refuser', 6, 40);
        $c = $this->envoye('À annuler', 6, 40);
        $this->connecter($this->commercial, $this->a);
        $this->svc->accepter($this->commercial, (int) $a->id, ['date_decision' => now()->toDateString(), 'signataire_client' => 'M. Rakoto']);
        $this->svc->refuser($this->commercial, (int) $b->id, 'Choix d’un concurrent', false);
        $this->svc->annuler($this->commercial, (int) $c->id, 'Demande retirée');
        self::assertSame([], $this->ids());
        $vieux = $this->envoye('Oublié', 60, -45);
        self::assertSame([], $this->ids());
        self::assertSame(1, RelancesDevis027::comptesParSociete($this->a)[$this->a]['a_cloturer']);
        $this->svc->refuser($this->commercial, (int) $vieux->id, 'Sans suite, clôturé', false);
        self::assertSame(0, RelancesDevis027::comptesParSociete($this->a)[$this->a]['a_cloturer'] ?? 0);
    }

    // ---------------------------------------------------------------- enregistrement

    public function test_enregistrement_validations_audit_et_historique(): void
    {
        $d = $this->envoye('Devis relancé', 6, 40);
        $ok = ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Devis renvoyé par e-mail'];
        $enr = fn (array $sur) => fn () => $this->rel->enregistrer($this->commercial, (int) $d->id, $sur + $ok);
        $this->connecter($this->commercial, $this->a);
        $this->refus($enr(['canal' => 'pigeon']), 'canal', 'canal inconnu');
        $this->refus($enr(['note' => 'ok']), 'note', 'note trop courte');
        $this->refus($enr(['note' => str_repeat('x', 501)]), 'note', 'note trop longue');
        $this->refus($enr(['date_relance' => now()->addDay()->toDateString()]), 'date_relance', 'date future');
        $this->refus($enr(['date_relance' => '2026-02-31']), 'date_relance', 'date invalide');
        $this->refus($enr(['date_relance' => now()->subDays(7)->toDateString()]), 'date_relance', 'avant l’envoi');
        $this->refus($enr(['prochaine_relance' => now()->toDateString()]), 'prochaine_relance', 'prochaine = relance');
        $this->refus($enr(['prochaine_relance' => now()->subDay()->toDateString()]), 'prochaine_relance', 'prochaine avant la relance');
        $this->refus($enr(['prochaine_relance' => now()->addDays(366)->toDateString()]), 'prochaine_relance', 'prochaine trop lointaine');
        self::assertSame(0, DB::table('relances_devis_027')->count());

        $this->rel->enregistrer($this->commercial, (int) $d->id, $ok + ['prochaine_relance' => now()->addDays(5)->toDateString()]);
        $this->rel->enregistrer($this->commercial, (int) $d->id, ['date_relance' => now()->toDateString(), 'canal' => 'visite', 'note' => 'Visite sur site, décision attendue']);
        $h = $this->rel->historique((int) $d->id);
        self::assertSame(['visite', 'email'], array_map(static fn ($r) => $r->canal, $h), 'du plus récent au plus ancien');
        self::assertSame([$this->commercial->id ? 'Compte de test 026' : '', 'Compte de test 026'], array_map(static fn ($r) => $r->auteur, $h));
        self::assertSame(2, DB::table('audit_log')->where('table_name', 'relances_devis_027')->where('societe_id', $this->a)->count());

        foreach (['brouillon' => fn () => $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client]), [$this->ligne('B', 'ponctuel', '1', '100.00')]),
            'accepté' => fn () => $this->devisAccepte($this->commercial, $this->a, $this->donnees(['client_id' => $this->client]), [$this->ligne('A', 'ponctuel', '1', '100.00')])] as $nom => $fabrique) {
            $autre = $fabrique();
            $this->connecter($this->commercial, $this->a);
            $this->refus(fn () => $this->rel->enregistrer($this->commercial, (int) $autre->id, $ok), 'devis', 'devis '.$nom);
        }
    }

    public function test_droits_et_isolation(): void
    {
        $d = $this->envoye('Devis A', 6, 40);
        $ok = ['date_relance' => now()->toDateString(), 'canal' => 'telephone', 'note' => 'Appel au client'];
        foreach ([$this->comptable, $this->lecteurGroupe] as $interdit) {
            $this->connecter($interdit, $this->a);
            try {
                $this->rel->enregistrer($interdit, (int) $d->id, $ok);
                self::fail('403 attendu');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $this->connecter($this->directionB, $this->b);
        self::assertSame([], $this->ids());
        self::assertSame([], $this->rel->historique((int) $d->id));
        try {
            $this->rel->enregistrer($this->directionB, (int) $d->id, $ok);
            self::fail('404 attendu');
        } catch (ModelNotFoundException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(0, DB::table('relances_devis_027')->count());
        $commercialB = $this->membre('commercial', $this->b);
        $this->envoye('Devis B', 6, 40, $this->b, $commercialB);
        self::assertSame([1, 1], [count($this->ids()), RelancesDevis027::comptesParSociete($this->b)[$this->b]['a_relancer']]);
        $tous = RelancesDevis027::comptesParSociete(null);
        self::assertSame([1, 1], [$tous[$this->a]['a_relancer'], $tous[$this->b]['a_relancer']]);
    }

    public function test_le_pipeline_du_groupe_compte_les_relances_quelle_que_soit_lannee_affichee(): void
    {
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client, 'date_devis' => '2097-03-01', 'date_validite' => '2097-12-31']), [$this->ligne('Futur', 'ponctuel', '1', '1000.00')]);
        $this->svc->envoyer($this->commercial, (int) $d->id);
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(6)->toDateString()]);
        foreach ([2097, 2096] as $annee) {
            $g = $this->svc->syntheseGroupe($annee);
            self::assertSame(1, $g['total']['a_relancer'], 'liste de travail du moment, indépendante de l’année');
        }
        self::assertSame(1, array_column($this->svc->syntheseGroupe(2097)['lignes'], null, 'id')[$this->a]['a_relancer']);
        self::assertSame(0, array_column($this->svc->syntheseGroupe(2097)['lignes'], null, 'id')[$this->b]['a_relancer']);
    }

    public function test_contraintes_sql_du_journal_de_relances(): void
    {
        $d = $this->envoye('Devis', 6, 40);
        $base = ['societe_id' => $this->a, 'devis_id' => $d->id, 'date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'ok'];
        DB::table('relances_devis_027')->insert($base);
        foreach (['prochaine = relance' => array_merge($base, ['prochaine_relance' => now()->toDateString()]),
            'prochaine avant la relance' => array_merge($base, ['prochaine_relance' => now()->subDay()->toDateString()]),
            'canal hors liste' => array_merge($base, ['canal' => 'pigeon'])] as $cas => $ligne) {
            try {
                DB::table('relances_devis_027')->insert($ligne);
                self::fail('Contrainte attendue : '.$cas);
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    // ---------------------------------------------------------------- HTTP

    public function test_parcours_http_des_relances(): void
    {
        $d = $this->envoye('Surveillance du dépôt', 6, 40);
        DB::table('clients')->where('id', $this->client)->update(['email' => 'client@example.invalid']);
        $this->http($this->commercial, $this->a)->get('/commercial/devis/relances')->assertOk()->assertSee('Devis à relancer')->assertSee($d->numero)
            ->assertSee('Sans réponse')->assertSee('mailto:', false);
        $page = $this->http($this->commercial, $this->a)->get('/commercial/devis/relances?categorie=expire')->assertOk();
        $page->assertDontSee($d->numero);
        $this->http($this->commercial, $this->a)->get('/commercial/devis/relances?categorie=inconnue')->assertSessionHasErrors('categorie');
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Enregistrer une relance');
        $this->http($this->commercial, $this->a)->get('/commercial/devis')->assertOk()->assertSee('À relancer')->assertSee(route('commercial.devis.relances'), false);

        $url = '/commercial/devis/'.$d->id.'/relancer';
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'pigeon', 'note' => 'Appel'])->assertSessionHasErrors('canal');
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->addDay()->toDateString(), 'canal' => 'email', 'note' => 'Appel'])->assertSessionHasErrors('date_relance');
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Appel', 'prochaine_relance' => now()->toDateString()])->assertSessionHasErrors('prochaine_relance');
        self::assertSame(0, DB::table('relances_devis_027')->count());
        $this->http($this->commercial, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'telephone', 'note' => 'Client absent, rappeler', 'retour' => 'liste'])
            ->assertRedirect(route('commercial.devis.relances'));
        $this->http($this->commercial, $this->a)->get('/commercial/devis/relances')->assertOk()->assertDontSee($d->numero);
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('Client absent, rappeler')->assertSee('Téléphone');

        $this->http($this->comptable, $this->a)->get('/commercial/devis/relances')->assertOk();
        $this->http($this->comptable, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Tentative sans droit'])->assertForbidden();
        $this->http($this->lecteurGroupe, $this->a)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Tentative sans droit'])->assertForbidden();
        $this->http($this->directionB, $this->b)->post($url, ['date_relance' => now()->toDateString(), 'canal' => 'email', 'note' => 'Autre société'])->assertNotFound();
        $this->http($this->directionB, $this->b)->get('/commercial/devis/relances')->assertOk()->assertDontSee($d->numero);
    }

    public function test_la_page_echappe_le_contenu_et_chiffre_le_courriel(): void
    {
        $this->connecter($this->commercial, $this->a);
        $d = $this->svc->creer($this->commercial, $this->donnees(['client_id' => $this->client, 'objet' => '<script>alert(1)</script> & "guillemets"']), [$this->ligne('P', 'ponctuel', '1', '1000.00')]);
        $this->svc->envoyer($this->commercial, (int) $d->id);
        DB::table('devis_commerciaux_025')->where('id', $d->id)->update(['date_envoi' => now()->subDays(6)->toDateString(), 'date_devis' => now()->subDays(7)->toDateString()]);
        DB::table('clients')->where('id', $this->client)->update(['email' => 'client@example.invalid']);
        $page = $this->http($this->commercial, $this->a)->get('/commercial/devis/relances')->assertOk();
        $page->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
        $page->assertSee('mailto:client@example.invalid?subject=', false)->assertSee('%3Cscript%3E', false);
        $this->http($this->commercial, $this->a)->post('/commercial/devis/'.$d->id.'/relancer', ['date_relance' => now()->toDateString(), 'canal' => 'autre', 'note' => '<b>gras</b> & co'])->assertRedirect();
        $this->http($this->commercial, $this->a)->get('/commercial/devis/'.$d->id)->assertOk()->assertSee('&lt;b&gt;gras&lt;/b&gt;', false)->assertDontSee('<b>gras</b>', false);
    }
}
```

### FILE: phpunit.fortitude027.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 027 — Tranches de facturation et relances de devis">
        <file>tests/Unit/TranchesEtRelances027UnitTest.php</file>
        <file>tests/Feature/TranchesFacturation027FeatureTest.php</file>
        <file>tests/Feature/RelancesDevis027FeatureTest.php</file>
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

### FILE: GUIDE_027_TRANCHES_ET_RELANCES.md | MODE: create
````markdown
# Livraison 027 — Facturation par tranches (acomptes) et relances de devis

Prérequis : livraisons 022, 024, 025 et 026 installées. Cette livraison **remplace 13 fichiers de la 025 et de la 026**
(sauvegardés dans `.fortitude_backups`) ; elle ne modifie aucun autre fichier du projet.

## 1. Facturation par tranches
Les lignes ponctuelles d'un devis accepté peuvent désormais être facturées **en plusieurs fois** :
- **Acompte** en pourcentage du total ponctuel (ex. 30 %) ou en montant HT, puis **tranches intermédiaires**, puis **solde**
  (« tout le reste »). Douze tranches au maximum.
- La nature de la tranche est déduite : « solde » si elle épuise le reste, « acompte » pour la première, « intermédiaire » ensuite.
- **TVA répartie sur le cumul facturé** (arrondi au centime sur le cumul) : la dernière tranche rétablit exactement le total de TVA du devis.
  Exemple : 230 000 HT dont 36 000 de TVA, acompte 30 % → 69 000 HT / 10 800 de TVA ; solde → 161 000 HT / 25 200.
- Une facture ne peut ni dépasser le reste à facturer, ni précéder l'acceptation du devis ou la tranche précédente.
- La fiche du devis liste les tranches (acompte, intermédiaire, solde) avec leurs factures et le reste à facturer ; l'écran « Devis à facturer »
  filtre : reste à facturer, facturés en partie, entièrement facturés, au moins une facture.
- L'indicateur « Ponctuel à facturer » (tableau de bord, pipeline du groupe) ne compte que le **reste** à facturer.
- Les liens créés par la livraison 026 (une facture pour tout le ponctuel) sont repris tels quels : ils valent « facture complète » (solde de rang 1).
- Droits inchangés : seule la comptabilité facture ; les restrictions par module (022) et les mandats (024) s'appliquent.

## 2. Relances de devis (sans tâche planifiée)
La liste **Devis à relancer** (Gestion commerciale) est **calculée à chaque consultation** : aucun traitement nocturne à installer.
Un devis **envoyé**, valable ou expiré depuis moins de 30 jours, y figure si :
- il n'a jamais été relancé et il est envoyé depuis 5 jours ou plus, **ou** sa validité expire dans 7 jours ou moins (ou a expiré) ;
- il a déjà été relancé et la **date de prochaine relance** prévue est atteinte ; à défaut de date, 3 jours se sont écoulés depuis la dernière relance.

Ordre de priorité : validité proche, rappel prévu, expiré récemment, sans réponse. Les devis envoyés **expirés depuis plus de 30 jours** sont
comptés « à clôturer » (à marquer refusés ou annulés).
- Enregistrement d'une relance : date, canal (téléphone, e-mail, visite, WhatsApp, autre), note obligatoire, prochaine relance facultative ;
  historique sur la fiche du devis, audit à chaque relance.
- Lien « Écrire » (e-mail pré-rempli avec le numéro et l'objet) quand le client ou le prospect a une adresse.
- Indicateurs « À relancer » et « à clôturer » sur le tableau de bord des devis ; colonne « À relancer » dans le pipeline du groupe
  (liste de travail du moment, indépendante de l'année affichée).
- Droits : lecture pour tout membre ; enregistrement pour direction, commercial et accès groupe complet.

## Installation
```cmd
php apply_patch.php livraison_027_tranches_et_relances.md
php artisan migrate
php apply_nav_027.php
php artisan optimize:clear
```
Le script de menu est sans danger si vous le relancez et sauvegarde le fichier modifié dans `.fortitude_backups`.
Retour arrière : restaurer les fichiers sauvegardés puis `php artisan migrate:rollback --step=1`
(supprime le journal des relances et les liens des tranches au-delà de la première ; les factures restent intactes).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude027.xml
vendor\bin\phpunit -c phpunit.fortitude026.xml
vendor\bin\phpunit -c phpunit.fortitude025.xml
```

## Recette manuelle
1. Devis accepté avec lignes ponctuelles : Facturation > Devis à facturer > Facturer ; choisir « acompte en pourcentage » (30) ; la facture porte
   30 % du HT et la TVA proportionnelle ; la fiche du devis affiche l'acompte et le reste à facturer.
2. « Facturer la suite » : choisir « tout le reste » ; la facture de solde porte exactement le reste du HT et de la TVA ; le devis est « entièrement facturé ».
3. Envoyer un devis dont la validité tombe dans 5 jours : il apparaît dans Devis à relancer (« Validité proche »).
4. Enregistrer une relance avec une prochaine date : le devis disparaît de la liste, puis réapparaît (« Rappel prévu ») à cette date.
5. Cliquer « Écrire » : le courriel s'ouvre avec l'objet et un texte prêt à envoyer.
6. Tableau de bord des devis : « À relancer » renvoie à la liste ; « Ponctuel à facturer » ne compte que le reste.

## Limites connues
- Les relances ne sont pas envoyées automatiquement (pas de messagerie intégrée) : l'application indique quoi relancer, quand, et prépare le courriel.
- Pas de facturation ligne par ligne : les tranches portent sur le montant HT ; la TVA est répartie au prorata (taux moyen si les lignes ont des taux différents).
- Si une facture de tranche est annulée par un avoir, le lien avec le devis est conservé (historique) : le reste à facturer ne se rouvre pas automatiquement.
- Pendant la pause qui suit une relance, un devis reste masqué même si sa validité devient proche : indiquez une date de prochaine relance avant l'échéance.
````
