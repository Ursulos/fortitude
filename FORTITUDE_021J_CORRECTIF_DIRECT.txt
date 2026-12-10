# Fortitude — Livraison 021-J : Résiliations, restitutions et contrats

**Dépendances :** Fortitude 021-I installé, migration 021-I exécutée sur chaque base.

**Sécurité :** tests sur `fortitude_test` et sauvegarde de `fortitude` avant migration principale.

**Portée :** contrat 014, résiliation V2 et mouvements de stock 021-I ; dossiers de restitution et signalement des échéances à vérifier. Pas de création ni suppression automatique de factures.

### FILE: database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('dossiers_resiliation_021j', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('resiliation_id');
            $t->unsignedBigInteger('contrat_id');
            $t->unsignedInteger('client_id');
            $t->unsignedBigInteger('site_client_id')->nullable();
            $t->enum('nature', ['resiliation', 'suspension', 'retrait']);
            $t->enum('statut', ['demande', 'validee', 'cloturee', 'annulee'])->default('demande');
            $t->date('date_effet');
            $t->string('motif', 180);
            $t->text('observations')->nullable();
            $t->string('reference_demande', 80);
            $t->dateTime('valide_le')->nullable();
            $t->dateTime('cloture_le')->nullable();
            $t->boolean('controle_financier_effectue')->default(false);
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('valide_by')->nullable();
            $t->unsignedInteger('cloture_by')->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'resiliation_id'], 'uq_021j_legacy');
            $t->unique(['societe_id', 'reference_demande'], 'uq_021j_reference');
            $t->index(['societe_id', 'statut', 'date_effet'], 'ix_021j_direction');
            $t->index(['societe_id', 'contrat_id', 'statut'], 'ix_021j_contrat');
            $t->foreign('societe_id', 'fk_021j_societe')->references('id')->on('societes');
            $t->foreign('resiliation_id', 'fk_021j_legacy')->references('id')->on('resiliations');
            $t->foreign('contrat_id', 'fk_021j_contrat')->references('id')->on('contrats_clients');
            $t->foreign('client_id', 'fk_021j_client')->references('id')->on('clients');
            $t->foreign('site_client_id', 'fk_021j_site')->references('id')->on('sites_clients');
        });
        Schema::create('materiel_resiliation_021j', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->unsignedBigInteger('dossier_id');
            $t->unsignedInteger('article_id');
            $t->unsignedBigInteger('site_client_id')->nullable();
            $t->string('numero_serie', 80)->nullable();
            $t->decimal('quantite_attendue', 12, 2);
            $t->timestamp('created_at')->useCurrent();
            $t->index(['societe_id', 'dossier_id'], 'ix_021j_mat_dossier');
            $t->foreign('dossier_id', 'fk_021j_mat_dossier')->references('id')->on('dossiers_resiliation_021j');
            $t->foreign('article_id', 'fk_021j_mat_article')->references('id')->on('articles');
            $t->foreign('site_client_id', 'fk_021j_mat_site')->references('id')->on('sites_clients');
        });
        Schema::table('echeances_contrat', static function (Blueprint $t): void {
            $t->boolean('bloquee_021j')->default(false);
            $t->unsignedBigInteger('dossier_blocage_021j')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('echeances_contrat', static function (Blueprint $t): void {
            $t->dropColumn(['bloquee_021j', 'dossier_blocage_021j']);
        });
        Schema::dropIfExists('materiel_resiliation_021j');
        Schema::dropIfExists('dossiers_resiliation_021j');
    }
};
```

### FILE: app/Support/AccesResiliation021J.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccesResiliation021J
{
    public static function voir(User $user): bool
    {
        return AccesStock021I::voir($user);
    }

    public static function demander(User $user): bool
    {
        if (!$user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return self::role($user, ['direction', 'commercial']);
    }

    public static function valider(User $user): bool
    {
        if (!$user->actif || $user->acces_groupe === 'lecture') { return false; }
        if ($user->acces_groupe === 'complet') { return true; }
        return self::role($user, ['direction']);
    }

    public static function restituer(User $user): bool
    {
        return AccesStock021I::ecrire($user);
    }

    private static function role(User $user, array $roles): bool
    {
        return DB::table('user_societes')->where('societe_id', SocieteActive::id($user))
            ->where('user_id', $user->id)->whereIn('role', $roles)->exists();
    }
}
```

### FILE: app/Support/ReglesResiliation021J.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

final class ReglesResiliation021J
{
    public static function transition(string $ancien, string $action): bool
    {
        return match ($ancien) {
            'demande' => in_array($action, ['valider', 'annuler'], true),
            'validee' => $action === 'cloturer',
            default => false,
        };
    }

    public static function cleMateriel(int $article, ?int $site, ?string $serie): string
    {
        return $article.'|'.($site === null ? 'SANS_SITE' : $site).'|'.($serie ?? 'SANS_SERIE');
    }
}
```

### FILE: app/Services/Resiliation021J.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\ReglesResiliation021J as Regles;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Dossier lié au contrat 014, à la résiliation V2 et aux mouvements 021-I.
 * Aucun encaissement, avoir, facture ni mouvement de stock n'est créé lors de
 * la validation administrative. Le retour n'existe qu'après constat physique.
 */
final class Resiliation021J
{
    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    private static function nombre(mixed $val): BigDecimal
    {
        return BigDecimal::of((string) ($val ?? '0'))->toScale(2);
    }

    private static function audit(int $societe, ?int $user, string $table, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $user, 'table_name' => $table, 'row_id' => $id,
            'action' => $action, 'avant' => $avant === null ? null : json_encode($avant, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public function creer(int $societe, array $d, ?int $user): int
    {
        return DB::transaction(function () use ($societe, $d, $user): int {
            $contrat = DB::table('contrats_clients')->where('societe_id', $societe)
                ->where('id', (int) $d['contrat_id'])->lockForUpdate()->first();
            if (!$contrat || !in_array($contrat->statut, ['actif', 'suspendu'], true)) {
                self::erreur('contrat_id', 'Contrat inexistant, hors société ou non actif/suspendu.');
            }
            if ($d['date_effet'] < (string)$contrat->date_debut) {
                self::erreur('date_effet', 'La date d’effet ne peut pas précéder le début du contrat.');
            }
            if (DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)
                ->where('contrat_id', $contrat->id)->whereIn('statut', ['demande', 'validee'])->exists()) {
                self::erreur('contrat_id', 'Ce contrat a déjà un dossier non clôturé.');
            }
            if ($d['nature'] === 'retrait' && $contrat->statut !== 'actif') {
                self::erreur('nature', 'Un retrait de matériel exige un contrat actif.');
            }
            $legacy = (int)DB::table('resiliations')->insertGetId([
                'societe_id' => $societe, 'client_id' => $contrat->client_id,
                'nature' => $d['nature'], 'date_resiliation' => $d['date_effet'],
                'affectation' => 'Contrat '.$contrat->reference,
                'observations' => $d['motif'].' — '.($d['observations'] ?? ''),
            ]);
            $id = (int)DB::table('dossiers_resiliation_021j')->insertGetId([
                'societe_id' => $societe, 'resiliation_id' => $legacy,
                'contrat_id' => $contrat->id, 'client_id' => $contrat->client_id,
                'site_client_id' => $contrat->site_client_id, 'nature' => $d['nature'],
                'statut' => 'demande', 'date_effet' => $d['date_effet'],
                'motif' => $d['motif'], 'observations' => $d['observations'] ?? null,
                'reference_demande' => $d['reference_demande'], 'created_by' => $user,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'create', null,
                ['contrat_id' => $contrat->id, 'resiliation_id' => $legacy, 'nature' => $d['nature'], 'date_effet' => $d['date_effet'], 'statut' => 'demande']);
            return $id;
        }, 3);
    }

    public function dossier(int $societe, int $id, bool $verrou = false): object
    {
        $q = DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)->where('id', $id);
        if ($verrou) { $q->lockForUpdate(); }
        $d = $q->first();
        abort_unless($d !== null, 404);
        return $d;
    }

    /** Matériels installés au moment de la validation, sans présumer qui en est propriétaire. */
    private function photographier(int $societe, object $dossier): void
    {
        if ($dossier->nature === 'suspension') { return; }
        $query = DB::table('mouvements_stock')->where('societe_id', $societe)
            ->where('client_id', $dossier->client_id)
            ->whereIn('type', ['sortie_installation', 'entree_retour_resiliation']);
        if ($dossier->site_client_id !== null) {
            $query->where('site_client_id_021i', $dossier->site_client_id);
        }
        $rows = $query->select(['article_id', 'site_client_id_021i', 'numero_serie'])
            ->selectRaw("SUM(CASE WHEN type='sortie_installation' THEN quantite ELSE -quantite END) AS restant")
            ->groupBy('article_id', 'site_client_id_021i', 'numero_serie')
            ->havingRaw('restant > 0')->get();
        foreach ($rows as $m) {
            DB::table('materiel_resiliation_021j')->insert([
                'societe_id' => $societe, 'dossier_id' => $dossier->id,
                'article_id' => $m->article_id, 'site_client_id' => $m->site_client_id_021i,
                'numero_serie' => $m->numero_serie, 'quantite_attendue' => (string) self::nombre($m->restant),
            ]);
        }
    }

    public function valider(int $societe, int $id, ?int $user): void
    {
        DB::transaction(function () use ($societe, $id, $user): void {
            $d = $this->dossier($societe, $id, true);
            if (!Regles::transition($d->statut, 'valider')) { self::erreur('statut', 'Ce dossier ne peut plus être validé.'); }
            if ($d->date_effet > now()->toDateString()) {
                self::erreur('date_effet', 'Date future : valider au jour de prise d’effet, afin de ne pas arrêter prématurément le contrat.');
            }
            $c = DB::table('contrats_clients')->where('societe_id', $societe)->where('id', $d->contrat_id)
                ->lockForUpdate()->first();
            if (!$c || !in_array($c->statut, ['actif', 'suspendu'], true)) {
                self::erreur('contrat_id', 'État du contrat incompatible avec la validation.');
            }
            if ($d->nature === 'suspension' && $c->statut !== 'actif') {
                self::erreur('contrat_id', 'Le contrat doit être actif pour être suspendu.');
            }
            if ($d->nature === 'retrait' && $c->statut !== 'actif') {
                self::erreur('contrat_id', 'Le retrait exige un contrat actif.');
            }
            $this->photographier($societe, $d);
            if ($d->nature !== 'retrait') {
                DB::table('contrats_clients')->where('id', $c->id)->where('societe_id', $societe)->update([
                    'statut' => $d->nature === 'suspension' ? 'suspendu' : 'clos', 'updated_at' => now(),
                ]);
                // Pas de suppression ni de modification du montant des échéances déjà produites.
                // Toute période qui chevauche la date d'effet est bloquée pour revue humaine.
                DB::table('echeances_contrat')->where('societe_id', $societe)
                    ->where('contrat_id', $c->id)->where('date_fin_periode', '>=', $d->date_effet)
                    ->update(['bloquee_021j' => 1, 'dossier_blocage_021j' => $id]);
                self::audit($societe, $user, 'contrats_clients', (int)$c->id, 'update', ['statut' => $c->statut],
                    ['statut' => $d->nature === 'suspension' ? 'suspendu' : 'clos', 'dossier' => $id]);
            }
            DB::table('dossiers_resiliation_021j')->where('id', $id)->where('societe_id', $societe)
                ->update(['statut' => 'validee', 'valide_le' => now(), 'valide_by' => $user, 'updated_at' => now()]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'update', ['statut' => 'demande'],
                ['statut' => 'validee', 'date_effet' => $d->date_effet]);
        }, 3);
    }

    /** Quantités attendues et effectivement revenues, issues UNIQUEMENT des mouvements de stock. */
    public function lignes(int $societe, object $d): array
    {
        $attendues = DB::table('materiel_resiliation_021j as r')
            ->join('articles as a', static function ($j): void {
                $j->on('a.id', '=', 'r.article_id')->on('a.societe_id', '=', 'r.societe_id');
            })->where('r.societe_id', $societe)->where('r.dossier_id', $d->id)
            ->select('r.*', 'a.reference as article_reference', 'a.designation as article_nom')
            ->orderBy('a.designation')->get();
        $revenus = DB::table('mouvements_stock')->where('societe_id', $societe)
            ->where('resiliation_id_021i', $d->resiliation_id)
            ->where('type', 'entree_retour_resiliation')
            ->select(['article_id', 'site_client_id_021i', 'numero_serie'])
            ->selectRaw('SUM(quantite) AS total')
            ->groupBy('article_id', 'site_client_id_021i', 'numero_serie')->get();
        $map = [];
        foreach ($revenus as $r) {
            $key = Regles::cleMateriel((int)$r->article_id, $r->site_client_id_021i === null ? null : (int)$r->site_client_id_021i, $r->numero_serie);
            $map[$key] = self::nombre($r->total);
        }
        $totalRestant = BigDecimal::of('0.00');
        $lignes = [];
        foreach ($attendues as $r) {
            $key = Regles::cleMateriel((int)$r->article_id, $r->site_client_id === null ? null : (int)$r->site_client_id, $r->numero_serie);
            $retour = $map[$key] ?? BigDecimal::of('0.00');
            $prevu = self::nombre($r->quantite_attendue);
            $reste = $prevu->minus($retour);
            if ($reste->isLessThan(BigDecimal::zero())) {
                throw new \LogicException('Retours supérieurs au stock attendu : audit manuel requis.');
            }
            $r->quantite_revenue = (string)$retour;
            $r->quantite_restante = (string)$reste;
            $lignes[] = $r;
            $totalRestant = $totalRestant->plus($reste);
        }
        return ['lignes' => $lignes, 'reste' => (string)$totalRestant];
    }

    public function restituer(int $societe, int $dossier, int $ligne, array $d, ?int $user, StockMateriel021I $stock): void
    {
        DB::transaction(function () use ($societe, $dossier, $ligne, $d, $user, $stock): void {
            $r = $this->dossier($societe, $dossier, true);
            if ($r->statut !== 'validee' || !in_array($r->nature, ['resiliation', 'retrait'], true)) {
                self::erreur('statut', 'Une restitution exige une résiliation ou un retrait validé et non clôturé.');
            }
            $attendu = DB::table('materiel_resiliation_021j')->where('societe_id', $societe)
                ->where('dossier_id', $dossier)->where('id', $ligne)->first();
            abort_unless($attendu !== null, 404);
            $solde = collect($this->lignes($societe, $r)['lignes'])->firstWhere('id', $ligne);
            if (!$solde || self::nombre($d['quantite'])->isGreaterThan(self::nombre($solde->quantite_restante))) {
                self::erreur('quantite', 'Quantité supérieure au solde à récupérer dans ce dossier.');
            }
            $stock->mouvement($societe, [
                'article_id' => $attendu->article_id, 'date_mouvement' => $d['date_mouvement'],
                'type' => 'entree_retour_resiliation', 'quantite' => $d['quantite'],
                'client_id' => $r->client_id, 'site_client_id_021i' => $attendu->site_client_id,
                'resiliation_id_021i' => $r->resiliation_id, 'numero_serie' => $attendu->numero_serie,
                'reference_document' => $d['reference_document'], 'observations' => $d['observations'] ?? null,
                'operation_uuid_021i' => $d['operation_uuid_021i'],
            ], $user);
        }, 3);
    }

    public function cloturer(int $societe, int $id, ?int $user): void
    {
        DB::transaction(function () use ($societe, $id, $user): void {
            $d = $this->dossier($societe, $id, true);
            if (!Regles::transition($d->statut, 'cloturer')) { self::erreur('statut', 'Seul un dossier validé peut être clôturé.'); }
            if (self::nombre($this->lignes($societe, $d)['reste'])->isGreaterThan(BigDecimal::zero())) {
                self::erreur('materiel', 'Restitution incomplète : le matériel attendu reste chez le client.');
            }
            DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)->where('id', $id)
                ->update(['statut' => 'cloturee', 'cloture_le' => now(), 'cloture_by' => $user,
                    'controle_financier_effectue' => 1, 'updated_at' => now()]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'update', ['statut' => 'validee'],
                ['statut' => 'cloturee', 'controle_financier_effectue' => true,
                    'note' => 'Vérification manuelle des impayés et des échéances déclarée, sans modification de facture.']);
        }, 3);
    }

    public function annuler(int $societe, int $id, ?int $user): void
    {
        DB::transaction(function () use ($societe, $id, $user): void {
            $d = $this->dossier($societe, $id, true);
            if (!Regles::transition($d->statut, 'annuler')) { self::erreur('statut', 'Annulation possible uniquement avant validation.'); }
            DB::table('dossiers_resiliation_021j')->where('societe_id', $societe)->where('id', $id)
                ->update(['statut' => 'annulee', 'updated_at' => now()]);
            self::audit($societe, $user, 'dossiers_resiliation_021j', $id, 'update', ['statut' => 'demande'], ['statut' => 'annulee']);
        }, 3);
    }
}
```

### FILE: app/Services/StockMateriel021I.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Un seul journal de mouvements V2 fait foi : les installations diminuent le dépôt
 * et augmentent le parc client ; les retours de résiliation font l'inverse.
 * Les écritures sont append-only ; un ajustement documenté corrige une erreur.
 */
final class StockMateriel021I
{
    public const ENTREES = ['entree_achat','entree_retour_resiliation','entree_ajustement','entree_retour_sav'];
    public const SORTIES = ['sortie_installation','sortie_sav','sortie_perte_casse','sortie_ajustement'];
    public const LIBELLES = [
        'entree_achat'=>'Entrée achat',
        'sortie_installation'=>'Installation chez un client',
        'entree_retour_resiliation'=>'Retour après résiliation / retrait',
        'sortie_sav'=>'Sortie SAV / remplacement',
        'entree_retour_sav'=>'Retour SAV au dépôt',
        'sortie_perte_casse'=>'Perte ou casse',
        'entree_ajustement'=>'Ajustement positif d’inventaire',
        'sortie_ajustement'=>'Ajustement négatif d’inventaire',
    ];

    private static function nombre(string|int|float|null $n): BigDecimal
    {
        return BigDecimal::of((string)($n ?? '0'))->toScale(2);
    }

    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => $message]);
    }

    /** Le stock est calculé par article, jamais stocké comme compteur mutable. */
    private function stock(int $societe,int $article,?string $numeroSerie=null): BigDecimal
    {
        $q=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$article);
        if ($numeroSerie !== null) { $q->where('numero_serie',$numeroSerie); }
        $val=$q->selectRaw("COALESCE(SUM(CASE WHEN type LIKE 'entree_%' THEN quantite ELSE -quantite END),0) AS total")->value('total');
        return self::nombre($val);
    }

    private function installe(int $societe,int $article,int $client,?int $site,?string $serie): BigDecimal
    {
        $q=DB::table('mouvements_stock')->where('societe_id',$societe)
            ->where('article_id',$article)->where('client_id',$client)
            ->whereIn('type',['sortie_installation','entree_retour_resiliation']);
        $site===null ? $q->whereNull('site_client_id_021i') : $q->where('site_client_id_021i',$site);
        if ($serie!==null) { $q->where('numero_serie',$serie); }
        return self::nombre($q->selectRaw("COALESCE(SUM(CASE WHEN type = 'sortie_installation' THEN quantite ELSE -quantite END),0) AS total")->value('total'));
    }

    /** Validation et insertion atomiques, avec verrou sur l'article pour sérialiser les sorties concurrentes. */
    public function mouvement(int $societe, array $d, ?int $user): int
    {
        return DB::transaction(function () use ($societe,$d,$user): int {
            // Même ordre de verrous que le dossier 021-J : dossier puis article.
            $suivi021j = null;
            if (isset($d['resiliation_id_021i'])) {
                $suivi021j = DB::table('dossiers_resiliation_021j')
                    ->where('societe_id', $societe)->where('resiliation_id', (int)$d['resiliation_id_021i'])
                    ->lockForUpdate()->first();
                if ($suivi021j !== null && $suivi021j->statut !== 'validee') {
                    self::erreur('resiliation_id_021i', 'Dossier 021-J non validé ou déjà clôturé : retour impossible.');
                }
            }
            $a=DB::table('articles')->where('societe_id',$societe)->where('id',$d['article_id'])->lockForUpdate()->first();
            if (!$a || !$a->actif) { self::erreur('article_id','Article absent ou inactif dans cette société.'); }
            $type=(string)$d['type'];
            if (!isset(self::LIBELLES[$type])) { self::erreur('type','Type de mouvement inconnu.'); }
            $q=self::nombre($d['quantite']);
            if ($q->isLessThanOrEqualTo(BigDecimal::zero())) { self::erreur('quantite','La quantité doit être strictement positive.'); }
            $date=(string)$d['date_mouvement'];
            // Les écritures chronologiques évitent les soldes négatifs cachés dans le passé.
            $dernier=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$a->id)->max('date_mouvement');
            if ($dernier && $date < (string)$dernier) { self::erreur('date_mouvement','Date antérieure au dernier mouvement de cet article ; utiliser une correction datée.'); }
            $client=isset($d['client_id']) ? (int)$d['client_id'] : null;
            $site=isset($d['site_client_id_021i']) ? (int)$d['site_client_id_021i'] : null;
            $resiliation=isset($d['resiliation_id_021i']) ? (int)$d['resiliation_id_021i'] : null;
            $serie=trim((string)($d['numero_serie']??''));
            $serie=$serie!=='' ? $serie : null;
            $associeClient=in_array($type,['sortie_installation','entree_retour_resiliation'],true);
            if ($associeClient && $client===null) { self::erreur('client_id','Client obligatoire pour une installation ou un retour de résiliation.'); }
            if (!$associeClient && ($client!==null || $site!==null || $resiliation!==null)) {
                self::erreur('client_id','Ce mouvement de dépôt ne peut pas être rattaché à un client, site ou dossier de résiliation.');
            }
            if ($client!==null && !DB::table('clients')->where('societe_id',$societe)->where('id',$client)->exists()) {
                self::erreur('client_id','Client inconnu pour cette société.');
            }
            if ($site!==null && !DB::table('sites_clients')->where('societe_id',$societe)->where('client_id',$client)->where('id',$site)->exists()) {
                self::erreur('site_client_id_021i','Le site ne correspond pas au client sélectionné.');
            }
            if ($resiliation!==null) {
                if ($type!=='entree_retour_resiliation') { self::erreur('resiliation_id_021i','Référence de résiliation réservée aux retours.'); }
                $r=DB::table('resiliations')->where('societe_id',$societe)->where('client_id',$client)->where('id',$resiliation)->first();
                if (!$r || !in_array($r->nature,['resiliation','retrait'],true) || $date < $r->date_resiliation) {
                    self::erreur('resiliation_id_021i','Résiliation/retrait introuvable, d’un autre client ou postérieur au retour.');
                }
            }
            if ((bool)$a->suivi_serie_021i && $serie===null) { self::erreur('numero_serie','Numéro de série obligatoire pour cet article.'); }
            if ($serie!==null && !$q->isEqualTo(BigDecimal::one())) { self::erreur('quantite','Un mouvement avec numéro de série doit porter sur une seule unité.'); }
            $stock=$this->stock($societe,(int)$a->id);
            if (in_array($type,self::SORTIES,true) && $stock->isLessThan($q)) {
                self::erreur('quantite','Stock insuffisant : sortie impossible.');
            }
            if ($type==='entree_retour_resiliation' && $this->installe($societe,(int)$a->id,(int)$client,$site,$serie)->isLessThan($q)) {
                self::erreur('quantite','Retour impossible : quantité supérieure au matériel installé chez ce client et ce site.');
            }
            if ($suivi021j !== null) {
                if ($type !== 'entree_retour_resiliation' || (int)$suivi021j->client_id !== $client
                    || $suivi021j->nature === 'suspension'
                    || ($suivi021j->site_client_id !== null && (int)$suivi021j->site_client_id !== $site)) {
                    self::erreur('resiliation_id_021i', 'Retour non conforme au client, au site ou à la nature du dossier.');
                }
                $attendu = DB::table('materiel_resiliation_021j')
                    ->where('societe_id', $societe)->where('dossier_id', $suivi021j->id)
                    ->where('article_id', $a->id);
                $site===null ? $attendu->whereNull('site_client_id') : $attendu->where('site_client_id', $site);
                $serie===null ? $attendu->whereNull('numero_serie') : $attendu->where('numero_serie', $serie);
                $total = self::nombre($attendu->sum('quantite_attendue'));
                if ($total->isLessThanOrEqualTo(BigDecimal::zero())) {
                    self::erreur('article_id', 'Ce matériel ne figure pas dans le relevé validé de ce dossier.');
                }
                $fait = DB::table('mouvements_stock')->where('societe_id', $societe)
                    ->where('resiliation_id_021i', $suivi021j->resiliation_id)
                    ->where('article_id', $a->id)->where('type','entree_retour_resiliation');
                $site===null ? $fait->whereNull('site_client_id_021i') : $fait->where('site_client_id_021i', $site);
                $serie===null ? $fait->whereNull('numero_serie') : $fait->where('numero_serie', $serie);
                if ($total->minus(self::nombre($fait->sum('quantite')))->isLessThan($q)) {
                    self::erreur('quantite', 'Retour supérieur à la quantité restant à restituer dans le dossier.');
                }
            }
            if ($serie!==null) {
                $soldeSerie=$this->stock($societe,(int)$a->id,$serie);
                if (in_array($type,self::SORTIES,true) && $soldeSerie->isLessThan(BigDecimal::one())) {
                    self::erreur('numero_serie','Cette série n’est pas disponible au dépôt.');
                }
                if (in_array($type,self::ENTREES,true) && $soldeSerie->isGreaterThanOrEqualTo(BigDecimal::one())) {
                    self::erreur('numero_serie','Cette série est déjà présente au dépôt.');
                }
                // Une série déjà installée ne peut pas être réintroduite par un faux achat
                // ou un ajustement : seul le retour physique du client autorise son entrée.
                if (in_array($type,['sortie_installation','entree_achat','entree_ajustement','entree_retour_sav'],true)) {
                    $ailleurs=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$a->id)
                        ->where('numero_serie',$serie)->whereIn('type',['sortie_installation','entree_retour_resiliation'])
                        ->selectRaw("COALESCE(SUM(CASE WHEN type='sortie_installation' THEN quantite ELSE -quantite END),0) AS total")->value('total');
                    if (self::nombre($ailleurs)->isGreaterThan(BigDecimal::zero())) { self::erreur('numero_serie','Cette série est encore affectée à un client : retour physique obligatoire avant toute nouvelle affectation.'); }
                }
            }
            if (DB::table('mouvements_stock')->where('societe_id',$societe)
                ->where('operation_uuid_021i',$d['operation_uuid_021i'])->exists()) {
                self::erreur('operation_uuid_021i','Ce mouvement a déjà été enregistré. Actualisez le formulaire avant un nouvel envoi.');
            }
            $id=(int)DB::table('mouvements_stock')->insertGetId([
                'societe_id'=>$societe,'date_mouvement'=>$date,'article_id'=>$a->id,
                'type'=>$type,'quantite'=>(string)$q,'client_id'=>$client,
                'site_client_id_021i'=>$site,'resiliation_id_021i'=>$resiliation,
                'numero_serie'=>$serie,'reference_document'=>$d['reference_document']??null,
                'observations'=>$d['observations']??null,'operation_uuid_021i'=>$d['operation_uuid_021i'],
                'created_by'=>$user,
            ]);
            DB::table('audit_log')->insert([
                'societe_id'=>$societe,'user_id'=>$user,'table_name'=>'mouvements_stock',
                'row_id'=>$id,'action'=>'create','avant'=>null,'apres'=>json_encode([
                    'type'=>$type,'article_id'=>$a->id,'client_id'=>$client,'site_client_id_021i'=>$site,
                    'resiliation_id_021i'=>$resiliation,'quantite'=>(string)$q,'numero_serie'=>$serie,
                    'reference_document'=>$d['reference_document']??null,
                ], JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            ]);
            return $id;
        },3);
    }

    public function inventaire(int $societe,?string $au=null): \Illuminate\Support\Collection
    {
        return DB::table('articles as a')
            ->leftJoin('mouvements_stock as m',static function($j) use ($au):void {
                $j->on('m.article_id','=','a.id')->on('m.societe_id','=','a.societe_id');
                if ($au!==null) { $j->where('m.date_mouvement','<=',$au); }
            })
            ->where('a.societe_id',$societe)
            ->select(['a.id','a.reference','a.designation','a.categorie','a.unite','a.seuil_alerte','a.prix_achat','a.actif','a.suivi_serie_021i'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'entree_%' THEN m.quantite ELSE 0 END),0) AS entrees")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'sortie_%' THEN m.quantite ELSE 0 END),0) AS sorties")
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type LIKE 'entree_%' THEN m.quantite WHEN m.type LIKE 'sortie_%' THEN -m.quantite ELSE 0 END),0) AS disponible")
            ->groupBy('a.id','a.reference','a.designation','a.categorie','a.unite','a.seuil_alerte','a.prix_achat','a.actif','a.suivi_serie_021i')
            ->orderBy('a.designation')->get();
    }

    public function materielClients(int $societe,?int $client=null): \Illuminate\Support\Collection
    {
        $q=DB::table('mouvements_stock as m')
            ->join('articles as a',static function($j):void { $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id'); })
            ->join('clients as c',static function($j):void { $j->on('c.id','=','m.client_id')->on('c.societe_id','=','m.societe_id'); })
            ->leftJoin('sites_clients as s',static function($j):void { $j->on('s.id','=','m.site_client_id_021i')->on('s.societe_id','=','m.societe_id'); })
            ->where('m.societe_id',$societe)->whereIn('m.type',['sortie_installation','entree_retour_resiliation']);
        if($client!==null) { $q->where('m.client_id',$client); }
        return $q->select(['m.article_id','m.client_id','m.site_client_id_021i','a.reference','a.designation','c.code as client_code','c.nom as client_nom','s.nom as site_nom'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type='sortie_installation' THEN m.quantite ELSE -m.quantite END),0) AS installe")
            ->groupBy('m.article_id','m.client_id','m.site_client_id_021i','a.reference','a.designation','c.code','c.nom','s.nom')
            ->havingRaw('installe > 0')->orderBy('c.nom')->orderBy('a.designation')->get();
    }

    public function seriesInstallees(int $societe,?int $client=null): \Illuminate\Support\Collection
    {
        $q=DB::table('mouvements_stock as m')->join('articles as a',static function($j):void {
            $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');
        })->where('m.societe_id',$societe)->whereIn('m.type',['sortie_installation','entree_retour_resiliation'])
            ->whereNotNull('m.numero_serie');
        if($client!==null) { $q->where('m.client_id',$client); }
        return $q->select(['m.article_id','m.client_id','m.site_client_id_021i','m.numero_serie','a.designation'])
            ->selectRaw("COALESCE(SUM(CASE WHEN m.type='sortie_installation' THEN m.quantite ELSE -m.quantite END),0) AS solde")
            ->groupBy('m.article_id','m.client_id','m.site_client_id_021i','m.numero_serie','a.designation')
            ->havingRaw('solde > 0')->orderBy('a.designation')->get();
    }
}
```

### FILE: app/Http/Controllers/Resiliation021JController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Resiliation021J;
use App\Services\StockMateriel021I;
use App\Support\AccesResiliation021J as Acces;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class Resiliation021JController extends Controller
{
    private function societe(Request $request, string $permission = 'voir'): int
    {
        abort_unless(match ($permission) {
            'demander' => Acces::demander($request->user()),
            'valider' => Acces::valider($request->user()),
            'restituer' => Acces::restituer($request->user()),
            default => Acces::voir($request->user()),
        }, 403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request): View
    {
        $s = $this->societe($request);
        $f = $request->validate(['statut' => ['nullable', Rule::in(['demande', 'validee', 'cloturee', 'annulee'])]]);
        $dossiers = DB::table('dossiers_resiliation_021j as d')
            ->join('contrats_clients as ct', static function ($j): void {
                $j->on('ct.id', '=', 'd.contrat_id')->on('ct.societe_id', '=', 'd.societe_id');
            })->join('clients as c', static function ($j): void {
                $j->on('c.id', '=', 'd.client_id')->on('c.societe_id', '=', 'd.societe_id');
            })->where('d.societe_id', $s);
        if (isset($f['statut'])) { $dossiers->where('d.statut', $f['statut']); }
        $dossiers = $dossiers->select('d.*', 'ct.reference as contrat_reference', 'c.nom as client_nom')
            ->orderByRaw("CASE d.statut WHEN 'demande' THEN 0 WHEN 'validee' THEN 1 ELSE 2 END")
            ->orderByDesc('d.id')->paginate(15)->withQueryString();
        $contrats = DB::table('contrats_clients as ct')->join('clients as c', static function ($j): void {
            $j->on('c.id', '=', 'ct.client_id')->on('c.societe_id', '=', 'ct.societe_id');
        })->where('ct.societe_id', $s)->whereIn('ct.statut', ['actif', 'suspendu'])
            ->select('ct.id', 'ct.reference', 'ct.statut', 'ct.client_id', 'c.nom as client_nom')
            ->orderBy('ct.reference')->get();
        $peutDemander = Acces::demander($request->user());
        return view('resiliations021j.index', compact('dossiers', 'contrats', 'f', 'peutDemander'));
    }

    public function show(Request $request, int $dossier, Resiliation021J $service): View
    {
        $s = $this->societe($request);
        $r = $service->dossier($s, $dossier);
        $contrat = DB::table('contrats_clients')->where('societe_id', $s)->where('id', $r->contrat_id)->first();
        $client = DB::table('clients')->where('societe_id', $s)->where('id', $r->client_id)->first();
        $parc = $service->lignes($s, $r);
        $impayes = DB::table('v_recouvrement_clients')->where('societe_id', $s)
            ->where('client_id', $r->client_id)->first(['total_du', 'impaye_echu', 'non_echu']);
        $echeances = DB::table('echeances_contrat')->where('societe_id', $s)
            ->where('contrat_id', $r->contrat_id)->orderBy('date_prevue')->get();
        $droits = [
            'demander' => Acces::demander($request->user()),
            'valider' => Acces::valider($request->user()),
            'restituer' => Acces::restituer($request->user()),
        ];
        return view('resiliations021j.show', compact('r', 'contrat', 'client', 'parc', 'impayes', 'echeances', 'droits'));
    }

    public function store(Request $request, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'demander');
        $d = $request->validate([
            'contrat_id' => ['required', 'integer', 'min:1'],
            'nature' => ['required', Rule::in(['resiliation', 'suspension', 'retrait'])],
            'date_effet' => ['required', 'date_format:Y-m-d'],
            'reference_demande' => ['required', 'string', 'max:80', Rule::unique('dossiers_resiliation_021j', 'reference_demande')->where('societe_id', $s)],
            'motif' => ['required', 'string', 'max:180'],
            'observations' => ['nullable', 'string', 'max:4000'],
        ]);
        $id = $service->creer($s, $d, (int)$request->user()->id);
        return redirect()->route('resiliations021j.show', $id)->with('succes', 'Demande enregistrée ; aucun stock ni facture modifiés.');
    }

    public function valider(Request $request, int $dossier, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'valider');
        $service->valider($s, $dossier, (int)$request->user()->id);
        return back()->with('succes', 'Résiliation appliquée au contrat ; le matériel à récupérer a été relevé.');
    }

    public function restituer(Request $request, int $dossier, int $ligne, Resiliation021J $service, StockMateriel021I $stock): RedirectResponse
    {
        $s = $this->societe($request, 'restituer');
        $d = $request->validate([
            'date_mouvement' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'quantite' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'reference_document' => ['required', 'string', 'max:80'],
            'observations' => ['nullable', 'string', 'max:2000'],
            'operation_uuid_021i' => ['required', 'uuid'],
            'controle_qualite' => ['accepted'],
        ]);
        $service->restituer($s, $dossier, $ligne, $d, (int)$request->user()->id, $stock);
        return back()->with('succes', 'Retour physique enregistré dans le journal de stock.');
    }

    public function cloturer(Request $request, int $dossier, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'valider');
        $request->validate(['verification_financiere' => ['accepted']]);
        $service->cloturer($s, $dossier, (int)$request->user()->id);
        return back()->with('succes', 'Dossier clôturé ; les éventuels impayés restent inchangés.');
    }

    public function annuler(Request $request, int $dossier, Resiliation021J $service): RedirectResponse
    {
        $s = $this->societe($request, 'valider');
        $service->annuler($s, $dossier, (int)$request->user()->id);
        return back()->with('succes', 'Demande annulée avant validation ; historique conservé.');
    }
}
```

### FILE: app/Http/Controllers/StockMateriel021IController.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\StockMateriel021I;
use App\Support\AccesStock021I;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class StockMateriel021IController extends Controller
{
    private function societe(Request $request,bool $ecrire=false): int
    {
        abort_unless($ecrire ? AccesStock021I::ecrire($request->user()) : AccesStock021I::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    public function index(Request $request,StockMateriel021I $service): View
    {
        $societe=$this->societe($request);
        $filtres=$request->validate([
            'client'=>['nullable','integer','min:1'],
            'au'=>['nullable','date_format:Y-m-d','before_or_equal:today'],
        ]);
        $client=isset($filtres['client']) ? (int)$filtres['client'] : null;
        if($client!==null) { abort_unless(DB::table('clients')->where('societe_id',$societe)->where('id',$client)->exists(),404); }
        $inventaire=$service->inventaire($societe,$filtres['au']??null);
        $installations=$service->materielClients($societe,$client);
        $series=$service->seriesInstallees($societe,$client);
        $mouvements=DB::table('mouvements_stock as m')
            ->join('articles as a',static function($j):void {$j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');})
            ->leftJoin('clients as c',static function($j):void {$j->on('c.id','=','m.client_id')->on('c.societe_id','=','m.societe_id');})
            ->where('m.societe_id',$societe)
            ->select('m.*','a.reference as article_reference','a.designation as article_designation','c.nom as client_nom')
            ->orderByDesc('m.date_mouvement')->orderByDesc('m.id')->paginate(20)->withQueryString();
        $clients=DB::table('clients')->where('societe_id',$societe)->orderBy('nom')->get(['id','code','nom']);
        $sites=DB::table('sites_clients')->where('societe_id',$societe)->orderBy('nom')->get(['id','client_id','code','nom']);
        $resiliations=DB::table('resiliations')->where('societe_id',$societe)
            ->whereIn('nature',['resiliation','retrait'])->orderByDesc('date_resiliation')->limit(100)
            ->get(['id','client_id','date_resiliation','nature']);
        $peutEcrire=AccesStock021I::ecrire($request->user());
        $alertes=$inventaire->filter(static fn($a)=>(float)$a->disponible <= (float)($a->seuil_alerte??-1))->count();
        return view('stock021i.index',compact('inventaire','installations','series','mouvements','clients','sites','resiliations','client','filtres','alertes','peutEcrire'));
    }

    public function client(Request $request,int $client,StockMateriel021I $service): View
    {
        $societe=$this->societe($request);
        $fiche=DB::table('clients')->where('societe_id',$societe)->where('id',$client)->first();
        abort_unless($fiche!==null,404);
        $installations=$service->materielClients($societe,$client);
        $series=$service->seriesInstallees($societe,$client);
        $historique=DB::table('mouvements_stock as m')->join('articles as a',static function($j):void {
            $j->on('a.id','=','m.article_id')->on('a.societe_id','=','m.societe_id');
        })->where('m.societe_id',$societe)->where('m.client_id',$client)
            ->select('m.*','a.reference as article_reference','a.designation as article_designation')
            ->orderByDesc('m.date_mouvement')->orderByDesc('m.id')->paginate(20);
        return view('stock021i.client',compact('fiche','installations','series','historique'));
    }

    public function article(Request $request): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $d=$request->validate([
            'reference'=>['required','string','max:40',Rule::unique('articles','reference')->where('societe_id',$societe)],
            'designation'=>['required','string','max:200'],
            'categorie'=>['nullable','string','max:100'],
            'unite'=>['nullable','string','max:20'],
            'seuil_alerte'=>['nullable','integer','min:0','max:100000000'],
            'prix_achat'=>['nullable','numeric','decimal:0,2','min:0','max:9999999999999.99'],
            'suivi_serie_021i'=>['required','boolean'],
        ]);
        DB::transaction(function () use ($societe,$d,$request):void {
            $id=DB::table('articles')->insertGetId(['societe_id'=>$societe,'actif'=>1]+$d);
            DB::table('audit_log')->insert(['societe_id'=>$societe,'user_id'=>$request->user()->id,
                'table_name'=>'articles','row_id'=>$id,'action'=>'create','avant'=>null,
                'apres'=>json_encode(['reference'=>$d['reference'],'designation'=>$d['designation']],JSON_UNESCAPED_UNICODE)]);
        });
        return redirect()->route('stock021i.index')->with('succes','Article créé pour la société active.');
    }

    public function modifierArticle(Request $request,int $article,StockMateriel021I $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $d=$request->validate([
            'designation'=>['required','string','max:200'],
            'categorie'=>['nullable','string','max:100'],
            'unite'=>['nullable','string','max:20'],
            'seuil_alerte'=>['nullable','integer','min:0','max:100000000'],
            'prix_achat'=>['nullable','numeric','decimal:0,2','min:0','max:9999999999999.99'],
            'actif'=>['required','boolean'],
            'suivi_serie_021i'=>['required','boolean'],
        ]);
        DB::transaction(function () use ($societe,$article,$d,$request,$service):void {
            $a=DB::table('articles')->where('societe_id',$societe)->where('id',$article)->lockForUpdate()->first();
            abort_unless($a!==null,404);
            $mouvements=DB::table('mouvements_stock')->where('societe_id',$societe)->where('article_id',$article)->exists();
            if ($mouvements && (bool)$a->suivi_serie_021i !== (bool)$d['suivi_serie_021i']) {
                throw ValidationException::withMessages(['suivi_serie_021i'=>'Le suivi des séries ne peut pas être modifié après le premier mouvement.']);
            }
            if (!(bool)$d['actif']) {
                $ligne=$service->inventaire($societe)->firstWhere('id',$article);
                $installe=$service->materielClients($societe)->where('article_id',$article)->sum('installe');
                if ($ligne && ((float)$ligne->disponible>0 || (float)$installe>0)) {
                    throw ValidationException::withMessages(['actif'=>'Article encore en dépôt ou installé chez des clients : désactivation refusée.']);
                }
            }
            DB::table('articles')->where('societe_id',$societe)->where('id',$article)->update($d);
            DB::table('audit_log')->insert(['societe_id'=>$societe,'user_id'=>$request->user()->id,
                'table_name'=>'articles','row_id'=>$article,'action'=>'update',
                'avant'=>json_encode((array)$a,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
                'apres'=>json_encode($d,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        });
        return back()->with('succes','Article mis à jour.');
    }

    public function mouvement(Request $request,StockMateriel021I $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $d=$request->validate([
            'article_id'=>['required','integer','min:1'],
            'date_mouvement'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'type'=>['required',Rule::in(array_keys(StockMateriel021I::LIBELLES))],
            'quantite'=>['required','numeric','decimal:0,2','gt:0','max:9999999999.99'],
            'client_id'=>['nullable','integer','min:1'],
            'site_client_id_021i'=>['nullable','integer','min:1'],
            'resiliation_id_021i'=>['nullable','integer','min:1'],
            'numero_serie'=>['nullable','string','max:80'],
            'reference_document'=>['required','string','max:80'],
            'observations'=>['nullable','string','max:2000'],
            'operation_uuid_021i'=>['required','uuid'],
        ]);
        if (isset($d['resiliation_id_021i']) && DB::table('dossiers_resiliation_021j')
            ->where('societe_id',$societe)->where('resiliation_id',(int)$d['resiliation_id_021i'])->exists()) {
            throw ValidationException::withMessages(['resiliation_id_021i' =>
                'Pour ce dossier, utiliser le formulaire de restitution contrôlée depuis Résiliations.']);
        }
        $service->mouvement($societe,$d,(int)$request->user()->id);
        return redirect()->route('stock021i.index')->with('succes','Mouvement enregistré ; les soldes du dépôt et du client sont actualisés.');
    }
}
```

### FILE: resources/views/resiliations021j/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021j.css') }}?v=1">
<main class="re21">
    <header class="re21-heading"><div><p class="re21-subtitle">GESTION CONTRACTUELLE · PAR SOCIÉTÉ</p><h1>Résiliations, suspensions et retraits</h1>
        <p>Du contrat jusqu'à la restitution physique du matériel. Les impayés restent suivis dans le recouvrement.</p></div>
        <a href="{{ route('stock021i.index') }}">Consulter le stock</a>
    </header>
    @if(session('succes'))<p class="re21-notice" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="re21-alert" role="alert"><strong>Vérifier les informations</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form method="get" action="{{ route('resiliations021j.index') }}" class="re21-filter">
        <label>Statut <select name="statut"><option value="">Tous</option>
            @foreach(['demande'=>'Demandes','validee'=>'Validées','cloturee'=>'Clôturées','annulee'=>'Annulées'] as $code=>$libelle)
            <option value="{{ $code }}" @selected(($f['statut'] ?? '')===$code)>{{ $libelle }}</option>@endforeach
        </select></label><button>Filtrer</button>
    </form>
    <section class="re21-card"><h2>Dossiers</h2><div class="re21-table"><table><thead><tr><th>Référence</th><th>Client / contrat</th><th>Type</th><th>Date d'effet</th><th>État</th><th></th></tr></thead><tbody>
        @forelse($dossiers as $d)<tr><td>{{ $d->reference_demande }}</td><td>{{ $d->client_nom }}<small>{{ $d->contrat_reference }}</small></td>
            <td>{{ ucfirst($d->nature) }}</td><td>{{ $d->date_effet }}</td><td>{{ $d->statut }}</td>
            <td><a href="{{ route('resiliations021j.show', $d->id) }}">Ouvrir</a></td></tr>
        @empty<tr><td colspan="6">Aucune demande de résiliation correspondant au filtre.</td></tr>@endforelse
    </tbody></table></div>{{ $dossiers->links() }}</section>
    @if($peutDemander)
        <details class="re21-card" @if($errors->any()) open @endif><summary>Nouvelle demande <small>Formulaire replié par défaut</small></summary>
            <form class="re21-form" method="post" action="{{ route('resiliations021j.store') }}">@csrf
                <label>Contrat <select name="contrat_id" required><option value="">Sélectionner un contrat</option>
                @foreach($contrats as $c)<option value="{{ $c->id }}" @selected(old('contrat_id')==$c->id)>{{ $c->reference }} — {{ $c->client_nom }} ({{ $c->statut }})</option>@endforeach
                </select></label>
                <label>Type <select name="nature" required><option value="resiliation" @selected(old('nature')==='resiliation')>Résiliation définitive</option>
                    <option value="suspension" @selected(old('nature')==='suspension')>Suspension</option>
                    <option value="retrait" @selected(old('nature')==='retrait')>Retrait de matériel (contrat maintenu)</option></select></label>
                <label>Date d'effet <input type="date" name="date_effet" required value="{{ old('date_effet', now()->toDateString()) }}"></label>
                <label>Référence de la demande <input name="reference_demande" maxlength="80" required value="{{ old('reference_demande') }}"></label>
                <label>Motif <input name="motif" maxlength="180" required value="{{ old('motif') }}"></label>
                <label>Observations <textarea name="observations" rows="3" maxlength="4000">{{ old('observations') }}</textarea></label>
                <div class="re21-wide"><button type="submit">Enregistrer la demande</button><p>La création ne résilie pas immédiatement le contrat. La direction valide explicitement la prise d'effet.</p></div>
            </form>
        </details>
    @endif
</main>
@endsection
```

### FILE: resources/views/resiliations021j/show.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021j.css') }}?v=1">
@php
    $fmt = static fn($v) => number_format((float)($v ?? 0), 2, ',', ' ');
@endphp
<main class="re21">
    <header class="re21-heading"><div><p class="re21-subtitle">DOSSIER DE RÉSILIATION</p><h1>{{ $r->reference_demande }}</h1>
        <p>{{ $client->nom ?? 'Client' }} · {{ $contrat->reference ?? 'Contrat' }} · {{ $r->nature }} · {{ $r->statut }}</p></div>
        <a href="{{ route('resiliations021j.index') }}">Tous les dossiers</a></header>
    @if(session('succes'))<p class="re21-notice" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="re21-alert" role="alert"><strong>Vérifier les informations</strong><ul>@foreach($errors->all() as $err)<li>{{ $err }}</li>@endforeach</ul></div>@endif
    <div class="re21-kpis">
        <article><span>Prise d'effet</span><strong>{{ $r->date_effet }}</strong></article>
        <article><span>État du contrat</span><strong>{{ $contrat->statut ?? '—' }}</strong></article>
        <article><span>Matériel à récupérer</span><strong>{{ $fmt($parc['reste']) }}</strong></article>
        <article><span>Solde client à suivre (MGA)</span><strong>{{ $fmt($impayes->total_du ?? 0) }}</strong></article>
    </div>
    <section class="re21-card"><h2>Contexte et décision</h2>
        <p><strong>Motif :</strong> {{ $r->motif }}</p>
        <p><strong>Référence :</strong> {{ $r->reference_demande }} · <strong>Site :</strong> {{ $r->site_client_id ?? 'Tous les sites du client' }}</p>
        @if($r->observations)<p>{{ $r->observations }}</p>@endif
        <p class="re21-muted">Une demande future ne prend effet qu'après validation à la date prévue. Aucune facture ni aucun impayé ne sont supprimés.</p>
        @if($r->statut==='demande' && $droits['valider'])
            <div class="re21-actions"><form method="post" action="{{ route('resiliations021j.valider',$r->id) }}">@csrf @method('PATCH')<button type="submit">Valider la prise d'effet</button></form>
            <form method="post" action="{{ route('resiliations021j.annuler',$r->id) }}">@csrf @method('PATCH')<button class="re21-secondary" type="submit">Annuler la demande</button></form></div>
        @endif
    </section>
    <details class="re21-card" open><summary>Matériel chez le client et restitutions <small>{{ count($parc['lignes']) }} référence(s) / série(s)</small></summary>
        <div class="re21-table"><table><thead><tr><th>Matériel</th><th>Site</th><th>Série</th><th>Attendu</th><th>Reçu</th><th>Restant</th></tr></thead><tbody>
        @forelse($parc['lignes'] as $l)<tr><td>{{ $l->article_reference }} — {{ $l->article_nom }}</td><td>{{ $l->site_client_id ?? 'Sans site' }}</td>
            <td>{{ $l->numero_serie ?? '—' }}</td><td>{{ $fmt($l->quantite_attendue) }}</td><td>{{ $fmt($l->quantite_revenue) }}</td><td>{{ $fmt($l->quantite_restante) }}</td></tr>
        @empty<tr><td colspan="6">@if($r->statut==='demande')Le relevé du matériel sera effectué à la validation.@else Aucun matériel à récupérer pour ce dossier. @endif</td></tr>@endforelse
        </tbody></table></div>
        @if($r->statut==='validee' && $r->nature!=='suspension' && $droits['restituer'])
            <details class="re21-inside"><summary>Enregistrer une restitution physique <small>Avec bon et contrôle d'état</small></summary>
                @foreach($parc['lignes'] as $l)
                    @if((float)$l->quantite_restante > 0)
                    <form method="post" class="re21-return" action="{{ route('resiliations021j.restituer', [$r->id,$l->id]) }}">@csrf
                        <input type="hidden" name="operation_uuid_021i" value="{{ (string)\Illuminate\Support\Str::uuid() }}">
                        <strong>{{ $l->article_reference }} {{ $l->numero_serie ? '· '.$l->numero_serie : '' }} — reste {{ $fmt($l->quantite_restante) }}</strong>
                        <label>Date <input type="date" name="date_mouvement" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}" required></label>
                        <label>Quantité <input type="number" name="quantite" min="0.01" max="{{ $l->quantite_restante }}" step="0.01" value="{{ $l->numero_serie ? '1' : $l->quantite_restante }}" required></label>
                        <label>Bon de retour <input name="reference_document" maxlength="80" required></label>
                        <label>Observation <input name="observations" maxlength="2000"></label>
                        <label class="re21-check"><input type="checkbox" name="controle_qualite" value="1" required>Matériel physiquement reçu et contrôlé comme réutilisable avant remise au dépôt</label>
                        <button type="submit">Confirmer le retour</button>
                    </form>
                    @endif
                @endforeach
            </details>
        @endif
        <p class="re21-muted">Les retours ne modifient le dépôt qu'après constat physique. Un matériel défectueux ne doit pas être réintroduit comme disponible : traitement SAV / quarantaine séparé à prévoir.</p>
        <p><a href="{{ route('stock021i.client',$r->client_id) }}">Voir l'historique complet du matériel chez ce client</a></p>
    </details>
    <details class="re21-card"><summary>Échéances et recouvrement <small>Vérification humaine requise</small></summary>
        <div class="re21-table"><table><thead><tr><th>Période</th><th>Montant HT prévisionnel</th><th>Statut</th><th>Bloquée</th></tr></thead><tbody>
        @forelse($echeances as $e)<tr><td>{{ $e->date_debut_periode }} → {{ $e->date_fin_periode }}</td><td>{{ $fmt($e->montant_ht_previsionnel) }}</td>
            <td>{{ $e->statut }}</td><td>{{ $e->bloquee_021j ? 'À contrôler' : 'Non' }}</td></tr>
        @empty<tr><td colspan="4">Aucune échéance prévue.</td></tr>@endforelse
        </tbody></table></div>
        <p class="re21-muted">Les périodes chevauchant la résiliation sont signalées sans suppression. Les factures émises ne sont jamais modifiées automatiquement. Le moteur de facturation indépendant doit encore appliquer ces blocages avant toute automatisation.</p>
        <p><strong>Impayés échus :</strong> {{ $fmt($impayes->impaye_echu ?? 0) }} MGA · <strong>Non échus :</strong> {{ $fmt($impayes->non_echu ?? 0) }} MGA.</p>
        <a href="{{ route('recouvrement.show',$r->client_id) }}">Consulter le recouvrement du client</a>
    </details>
    @if($r->statut==='validee' && $droits['valider'])
        <details class="re21-card"><summary>Clôturer le dossier <small>Seulement après retour intégral et vérification financière</small></summary>
            <div class="re21-pad"><p>La clôture ne signifie pas que les créances sont réglées. Vérifiez les factures, pénalités éventuelles et échéances sans les supprimer.</p>
                <form method="post" action="{{ route('resiliations021j.cloturer',$r->id) }}">@csrf @method('PATCH')
                    <label class="re21-check"><input type="checkbox" name="verification_financiere" value="1" required>J'ai contrôlé manuellement les créances et les échéances du client.</label>
                    <button type="submit" @disabled((float)$parc['reste'] > 0)>Clôturer le dossier</button>
                </form>
            </div>
        </details>
    @endif
</main>
@endsection
```

### FILE: resources/views/layouts/navigation019.blade.php | MODE: replace
```blade
<a class="nav-home-019" href="{{ route('tableau-de-bord') }}" @if(request()->routeIs('tableau-de-bord')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau de bord</span></a>
@if(\App\Support\AccesHolding::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('holding.*', 'groupe017.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'group'])<span>Holding et gouvernance</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('holding.index') }}" @if(request()->routeIs('holding.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Vue Holding</span></a>
            <a href="{{ route('groupe017.index') }}" @if(request()->routeIs('groupe017.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Gouvernance groupe</span></a>
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Client::class)
    <details class="nav-group-019" @if(request()->routeIs('clients.*', 'agences019.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients et agences</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('clients.index') }}" @if(request()->routeIs('clients.index', 'clients.show', 'clients.360', 'clients.edit', 'clients.create')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients 360°</span></a>
            <a href="{{ route('agences019.index') }}" @if(request()->routeIs('agences019.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'agency'])<span>Agences</span></a>
            @can('import', \App\Models\Client::class)<a href="{{ route('clients.import') }}">@include('layouts.icon019b', ['name' => 'import'])<span>Importer des clients</span></a>@endcan
        </div>
    </details>
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('import', \App\Models\Client::class)
    || \App\Support\AccesComptable::ecrire(auth()->user())
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Client::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class))
    <details class="nav-group-019" @if(request()->routeIs('imports020.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'import'])<span>Importation des données</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('imports020.index') }}" @if(request()->routeIs('imports020.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Centre d'importation</span></a>
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Prospect::class)
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a>
            <a href="{{ route('contrats.index') }}" @if(request()->routeIs('contrats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Contrats · Échéances</span></a>
        </div>
    </details>
@endcan
@if(\App\Support\AccesStock021I::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('stock021i.*','resiliations021j.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stocks et équipements</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('stock021i.index') }}" @if(request()->routeIs('stock021i.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stock · Matériel chez les clients</span></a>
            <a href="{{ route('resiliations021j.index') }}" @if(request()->routeIs('resiliations021j.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Résiliations · Retours de matériel</span></a>
        </div>
    </details>
@endif
@if(\App\Support\AccesCatalogue021::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('catalogue021.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Catalogue commercial</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('catalogue021.index') }}" @if(request()->routeIs('catalogue021.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Produits · Services · Tarifs</span></a>
        </div>
    </details>
@endif
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\FactureFournisseur::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\PrevisionTresorerie::class))
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','tresorerie021g.*','resultats021h.*','fournisseurs.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'finance'])<span>Finance et trésorerie</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\Facture::class)
            <a href="{{ route('factures.index') }}" @if(request()->routeIs('factures.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures</span></a>
            <a href="{{ route('encaissements.index') }}" @if(request()->routeIs('encaissements.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Encaissements</span></a>
            <a href="{{ route('encaissements.a-creer') }}" @if(request()->routeIs('encaissements.a-creer')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures à créer</span></a>
            <a href="{{ route('avoirs.index') }}" @if(request()->routeIs('avoirs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Avoirs</span></a>
            <a href="{{ route('rapprochement.index') }}" @if(request()->routeIs('rapprochement.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'link'])<span>Rapprochement</span></a>
            <a href="{{ route('statistiques.periode') }}" @if(request()->routeIs('statistiques.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Statistiques par période</span></a>
            @can('create', \App\Models\Facture::class)
                <a href="{{ route('imports-financiers.index') }}" @if(request()->routeIs('imports-financiers.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Importer les écritures</span></a>
            @endcan
            @endcan
            @can('viewAny', \App\Models\FactureFournisseur::class)
                <a href="{{ route('fournisseurs.index') }}" @if(request()->routeIs('fournisseurs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'truck'])<span>Factures fournisseurs</span></a>
            @endcan
            @can('viewAny', \App\Models\PrevisionTresorerie::class)
                <a href="{{ route('tresorerie.index') }}" @if(request()->routeIs('tresorerie.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Trésorerie</span></a>
                <a href="{{ route('tresorerie021f.index') }}" @if(request()->routeIs('tresorerie021f.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Décaissements réalisés</span></a>
                <a href="{{ route('tresorerie021g.index') }}" @if(request()->routeIs('tresorerie021g.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Soldes et rapprochements</span></a>
                <a href="{{ route('resultats021h.index') }}" @if(request()->routeIs('resultats021h.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Résultat de gestion</span></a>
                @if(in_array((string)(auth()->user()->acces_groupe ?? ''),['lecture','complet'],true))
                    <a href="{{ route('resultats021h.groupe') }}" @if(request()->routeIs('resultats021h.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif résultats groupe</span></a>
                @endif
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
    <details class="nav-group-019" @if(request()->routeIs('recouvrement.*','pilotage021c.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wallet'])<span>Recouvrement</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('recouvrement.index') }}" @if(request()->routeIs('recouvrement.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Situation clients</span></a>
            <a href="{{ route('pilotage021c.index') }}" @if(request()->routeIs('pilotage021c.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage financier avancé</span></a>
            <a href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">@include('layouts.icon019b', ['name' => 'wallet'])<span>Relances à faire</span></a>
            <a href="{{ route('recouvrement.rapport') }}" @if(request()->routeIs('recouvrement.rapport')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Compte rendu journalier</span></a>
        </div>
    </details>
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Reclamation::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\TicketService::class))
    <details class="nav-group-019" @if(request()->routeIs('operations.*','reclamations.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Service et opérations</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\TicketService::class)
                <a href="{{ route('operations.index') }}" @if(request()->routeIs('operations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>SAV · Interventions · Maintenance</span></a>
            @endcan
            @can('viewAny', \App\Models\Reclamation::class)
                <a href="{{ route('reclamations.index') }}" @if(request()->routeIs('reclamations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'alert'])<span>Réclamations clients</span></a>
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\TacheOperationnelle::class)
    <details class="nav-group-019" @if(request()->routeIs('travail018.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'tasks'])<span>Mon travail</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('travail018.index') }}" @if(request()->routeIs('travail018.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Tâches · Notifications</span></a>
        </div>
    </details>
@endcan
```

### FILE: public/css/fortitude021j.css | MODE: create
```css
.re21{max-width:1400px;margin:auto;color:var(--text,#263444);padding:1rem}.re21-heading{display:flex;justify-content:space-between;gap:1rem;align-items:start;margin-bottom:1.3rem}.re21-heading h1{font-size:1.5rem;margin:.2rem 0;font-weight:700}.re21-heading p{margin:.25rem 0}.re21-subtitle{font-size:.69rem;letter-spacing:.1em;color:#66717c}.re21-card,.re21-kpis article{border:1px solid #d9dde0;border-radius:9px;background:#fffefa;padding:1rem;box-shadow:0 1px 3px rgba(20,29,40,.04);margin:0 0 1rem}.re21-card h2{font-size:1.02rem;margin:.2rem 0 1rem}.re21-card summary{cursor:pointer;font-weight:650;padding:.2rem 0}.re21-card summary small{display:inline;color:#687786;font-weight:400;margin-left:.5rem}.re21-filter{display:flex;gap:.7rem;align-items:end;margin:1rem 0}.re21-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.75rem}.re21-kpis article{display:grid;gap:.45rem}.re21-kpis span,.re21-muted{font-size:.8rem;color:#6a7580}.re21-kpis strong{font-size:1.3rem;overflow-wrap:anywhere}.re21-table{overflow-x:auto;margin:.8rem 0}.re21-table table{border-collapse:collapse;width:100%;text-align:left;font-size:.85rem}.re21-table th,.re21-table td{padding:.7rem;border-bottom:1px solid #e4e6e7;vertical-align:top}.re21-table th{color:#576676;font-weight:650}.re21-table td small{display:block;color:#66717c;margin-top:.3rem}.re21-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:.8rem;padding-top:1rem}.re21 label{display:grid;gap:.35rem;font-size:.82rem}.re21 input:not([type=checkbox]),.re21 select,.re21 textarea{border:1px solid #c8ced2;border-radius:6px;padding:.6rem;background:white;max-width:100%;width:100%;font:inherit}.re21 button{border:0;border-radius:6px;padding:.63rem .9rem;background:#273445;color:white;cursor:pointer;font:inherit}.re21 button:disabled{opacity:.5;cursor:not-allowed}.re21 a{color:#284a71}.re21-wide{grid-column:1/-1}.re21-wide p{font-size:.78rem;color:#687786}.re21-actions{display:flex;gap:.6rem;flex-wrap:wrap}.re21 button.re21-secondary{background:#e4e7e9;color:#304152}.re21-notice,.re21-alert{padding:.85rem;border:1px solid #ced6d5;border-radius:7px;margin-bottom:1rem;background:#eff6f2}.re21-alert{background:#fff3f0;border-color:#ecd0c7}.re21-return{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.65rem;padding:.8rem 0;border-bottom:1px solid #e2e4e6}.re21-return strong,.re21-check{grid-column:1/-1}.re21-check{display:flex!important;flex-direction:row;align-items:start;gap:.5rem}.re21-check input{margin-top:.2rem}.re21-inside{padding:1rem 0}.re21-pad{padding:.7rem 0}@media(max-width:840px){.re21-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.re21-form,.re21-return{grid-template-columns:1fr 1fr}}@media(max-width:500px){.re21-kpis,.re21-form,.re21-return{grid-template-columns:1fr}.re21-heading{display:block}}
```

### FILE: routes/web.php | MODE: replace
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\Auth\ConnexionController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Controllers\AvoirController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\EncaissementController;
use App\Http\Controllers\FactureController;
use App\Http\Controllers\FournisseurController;
use App\Http\Controllers\ImportEcrituresController;
use App\Http\Controllers\RecouvrementController;
use App\Http\Controllers\RapprochementController;
use App\Http\Controllers\ReclamationController;
use App\Http\Controllers\SocieteController;
use App\Http\Controllers\TableauDeBordController;
use Illuminate\Support\Facades\Route;

Route::get('/connexion', [ConnexionController::class, 'form'])->name('connexion')->middleware('guest');
Route::post('/connexion', [ConnexionController::class, 'connexion'])->middleware('guest');
Route::post('/deconnexion', [ConnexionController::class, 'deconnexion'])->name('deconnexion')->middleware('auth');

// Le défi MFA reste accessible à une session authentifiée non encore vérifiée.
Route::middleware(['auth', 'throttle:30,1'])->group(function (): void {
    Route::get('/securite/mfa/configurer', [MfaController::class, 'configurer'])->name('mfa.configurer');
    Route::post('/securite/mfa/configurer', [MfaController::class, 'enregistrer'])
        ->middleware('throttle:5,1')->name('mfa.activer');
    Route::get('/securite/mfa/verifier', [MfaController::class, 'verifier'])->name('mfa.verifier');
    Route::post('/securite/mfa/verifier', [MfaController::class, 'valider'])
        ->middleware('throttle:5,1')->name('mfa.valider');
    Route::post('/securite/mfa/secours', [MfaController::class, 'secours'])
        ->middleware('throttle:5,1')->name('mfa.secours');
});

// Toutes les routes métier exigent le second facteur et respectent lecture groupe.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class])->group(function (): void {
    Route::get('/', TableauDeBordController::class)->name('tableau-de-bord');
    Route::post('/societe', [SocieteController::class, 'changer'])->name('societe.changer');

    // ROUTES-STOCK-021I : stock V2, équipements installés, retours et traçabilité.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/stock', [\App\Http\Controllers\StockMateriel021IController::class,'index'])->name('stock021i.index');
        Route::get('/stock/clients/{client}', [\App\Http\Controllers\StockMateriel021IController::class,'client'])->whereNumber('client')->name('stock021i.client');
        Route::post('/stock/articles', [\App\Http\Controllers\StockMateriel021IController::class,'article'])->middleware('throttle:10,1')->name('stock021i.article');
        Route::put('/stock/articles/{article}', [\App\Http\Controllers\StockMateriel021IController::class,'modifierArticle'])->whereNumber('article')->middleware('throttle:10,1')->name('stock021i.article.update');
        Route::post('/stock/mouvements', [\App\Http\Controllers\StockMateriel021IController::class,'mouvement'])->middleware('throttle:15,1')->name('stock021i.mouvement');
    });

    // ROUTES-RESILIATIONS-021J : contrat, restitution et clôture du dossier.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/resiliations', [\App\Http\Controllers\Resiliation021JController::class, 'index'])->name('resiliations021j.index');
        Route::post('/resiliations', [\App\Http\Controllers\Resiliation021JController::class, 'store'])
            ->middleware('throttle:10,1')->name('resiliations021j.store');
        Route::get('/resiliations/{dossier}', [\App\Http\Controllers\Resiliation021JController::class, 'show'])
            ->whereNumber('dossier')->name('resiliations021j.show');
        Route::patch('/resiliations/{dossier}/valider', [\App\Http\Controllers\Resiliation021JController::class, 'valider'])
            ->whereNumber('dossier')->middleware('throttle:10,1')->name('resiliations021j.valider');
        Route::post('/resiliations/{dossier}/materiel/{ligne}/retour', [\App\Http\Controllers\Resiliation021JController::class, 'restituer'])
            ->whereNumber('dossier')->whereNumber('ligne')->middleware('throttle:10,1')->name('resiliations021j.restituer');
        Route::patch('/resiliations/{dossier}/cloturer', [\App\Http\Controllers\Resiliation021JController::class, 'cloturer'])
            ->whereNumber('dossier')->middleware('throttle:10,1')->name('resiliations021j.cloturer');
        Route::patch('/resiliations/{dossier}/annuler', [\App\Http\Controllers\Resiliation021JController::class, 'annuler'])
            ->whereNumber('dossier')->middleware('throttle:10,1')->name('resiliations021j.annuler');
    });

    // ROUTES-COMPTE-RESULTAT-021H : données d'exercice, indépendantes des flux bancaires.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/resultats', [\App\Http\Controllers\CompteResultat021HController::class,'index'])
            ->name('resultats021h.index');
        Route::get('/resultats/groupe', [\App\Http\Controllers\CompteResultat021HController::class,'groupe'])
            ->name('resultats021h.groupe');
        Route::post('/resultats/ecritures', [\App\Http\Controllers\CompteResultat021HController::class,'store'])
            ->middleware('throttle:10,1')->name('resultats021h.store');
        Route::patch('/resultats/ecritures/{ecriture}/annuler', [\App\Http\Controllers\CompteResultat021HController::class,'annuler'])
            ->whereNumber('ecriture')->middleware('throttle:10,1')->name('resultats021h.annuler');
    });

    // ROUTES-PILOTAGE-021C : lecture seule, droits recouvrement contrôlés côté serveur.
    Route::get('/pilotage-financier', \App\Http\Controllers\PilotageFinancier021CController::class)
        ->middleware('throttle:30,1')->name('pilotage021c.index');

    // ROUTES-AGENCES-019 : agence interne de la société active, jamais site client.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/agences', [\App\Http\Controllers\Agence019Controller::class, 'index'])->name('agences019.index');
        Route::post('/agences', [\App\Http\Controllers\Agence019Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('agences019.store');
        Route::put('/agences/{agence}', [\App\Http\Controllers\Agence019Controller::class, 'update'])
            ->whereNumber('agence')->middleware('throttle:10,1')->name('agences019.update');
    });

    // ROUTES-CATALOGUE-021 : accès société active, MFA et lecture groupe hérités.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/catalogue', [\App\Http\Controllers\Catalogue021Controller::class, 'index'])->name('catalogue021.index');
        Route::post('/catalogue', [\App\Http\Controllers\Catalogue021Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('catalogue021.store');
        Route::get('/catalogue/{reference}/modifier', [\App\Http\Controllers\Catalogue021Controller::class, 'edit'])
            ->whereNumber('reference')->name('catalogue021.edit');
        Route::put('/catalogue/{reference}', [\App\Http\Controllers\Catalogue021Controller::class, 'update'])
            ->whereNumber('reference')->middleware('throttle:10,1')->name('catalogue021.update');
        Route::patch('/catalogue/{reference}/statut', [\App\Http\Controllers\Catalogue021Controller::class, 'statut'])
            ->whereNumber('reference')->middleware('throttle:10,1')->name('catalogue021.statut');
    });

    // ROUTES-TRAVAIL-018 : tâches et notifications internes, sans écriture comptable.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/travail', [\App\Http\Controllers\Travail018Controller::class, 'index'])->name('travail018.index');
        Route::post('/travail/taches', [\App\Http\Controllers\Travail018Controller::class, 'store'])
            ->middleware('throttle:10,1')->name('travail018.store');
        Route::get('/travail/taches/{tache}', [\App\Http\Controllers\Travail018Controller::class, 'show'])
            ->whereNumber('tache')->name('travail018.show');
        Route::patch('/travail/taches/{tache}/statut', [\App\Http\Controllers\Travail018Controller::class, 'statut'])
            ->whereNumber('tache')->name('travail018.statut');
        Route::patch('/travail/notifications/{notification}/lire', [\App\Http\Controllers\Travail018Controller::class, 'lire'])
            ->whereNumber('notification')->name('travail018.notifications.lire');
    });
    // ROUTES-GOUVERNANCE-GROUPE-017 : auth + MFA + lecture groupe hérités.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/groupe/gouvernance', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'index'])
            ->name('groupe017.index');
        Route::post('/groupe/societes', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'creerSociete'])
            ->middleware('throttle:5,1')->name('groupe017.societes.store');
        Route::post('/groupe/habilitations', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'attribuer'])
            ->middleware('throttle:10,1')->name('groupe017.habilitations.store');
        Route::delete('/groupe/habilitations', [\App\Http\Controllers\GouvernanceGroupe017Controller::class, 'retirer'])
            ->middleware('throttle:10,1')->name('groupe017.habilitations.destroy');
    });
    // ROUTES-CLIENTS
    // ROUTES-TRESORERIE-021G : soldes des comptes, transferts internes, relevés et rapprochements.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie/comptes', [\App\Http\Controllers\RapprochementBancaire021GController::class,'index'])
            ->name('tresorerie021g.index');
        Route::get('/tresorerie/comptes/{compte}', [\App\Http\Controllers\RapprochementBancaire021GController::class,'voirCompte'])
            ->whereNumber('compte')->name('tresorerie021g.compte');
        Route::post('/tresorerie/comptes/{compte}/ouverture', [\App\Http\Controllers\RapprochementBancaire021GController::class,'ouverture'])
            ->whereNumber('compte')->middleware('throttle:10,1')->name('tresorerie021g.ouverture');
        Route::post('/tresorerie/comptes/{compte}/releves', [\App\Http\Controllers\RapprochementBancaire021GController::class,'relever'])
            ->whereNumber('compte')->middleware('throttle:10,1')->name('tresorerie021g.releve');
        Route::post('/tresorerie/comptes/{compte}/lignes/{ligne}/rapprocher', [\App\Http\Controllers\RapprochementBancaire021GController::class,'rapprocher'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.rapprocher');
        Route::patch('/tresorerie/comptes/{compte}/lignes/{ligne}/dissocier', [\App\Http\Controllers\RapprochementBancaire021GController::class,'dissocier'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.dissocier');
        Route::patch('/tresorerie/comptes/{compte}/lignes/{ligne}/annuler', [\App\Http\Controllers\RapprochementBancaire021GController::class,'annulerLigne'])
            ->whereNumber('compte')->whereNumber('ligne')->middleware('throttle:10,1')->name('tresorerie021g.ligne.annuler');
        Route::post('/tresorerie/virements', [\App\Http\Controllers\RapprochementBancaire021GController::class,'virement'])
            ->middleware('throttle:10,1')->name('tresorerie021g.virement');
        Route::patch('/tresorerie/virements/{virement}/annuler', [\App\Http\Controllers\RapprochementBancaire021GController::class,'annulerVirement'])
            ->whereNumber('virement')->middleware('throttle:10,1')->name('tresorerie021g.virement.annuler');
    });
    // ROUTES-TRESORERIE-021F : journal des sorties effectivement payées, indépendant des prévisions.
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie/decaissements', [\App\Http\Controllers\Decaissements021FController::class,'index'])
            ->name('tresorerie021f.index');
        Route::post('/tresorerie/decaissements', [\App\Http\Controllers\Decaissements021FController::class,'store'])
            ->middleware('throttle:10,1')->name('tresorerie021f.store');
        Route::patch('/tresorerie/decaissements/{decaissement}/annuler',
            [\App\Http\Controllers\Decaissements021FController::class,'annuler'])
            ->whereNumber('decaissement')->middleware('throttle:10,1')->name('tresorerie021f.annuler');
    });
    // ROUTES-TRESORERIE-016
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/tresorerie', [\App\Http\Controllers\TresorerieController::class, 'index'])->name('tresorerie.index');
        Route::post('/tresorerie/previsions', [\App\Http\Controllers\TresorerieController::class, 'store'])
            ->middleware('throttle:10,1')->name('tresorerie.store');
        Route::patch('/tresorerie/previsions/{prevision}/annuler', [\App\Http\Controllers\TresorerieController::class, 'annuler'])
            ->whereNumber('prevision')->middleware('throttle:10,1')->name('tresorerie.annuler');
    });
    // ROUTES-OPERATIONS-015
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/operations', [\App\Http\Controllers\OperationsController::class, 'index'])->name('operations.index');
        Route::post('/operations/tickets', [\App\Http\Controllers\OperationsController::class, 'storeTicket'])->name('operations.tickets.store');
        Route::get('/operations/tickets/{ticket}', [\App\Http\Controllers\OperationsController::class, 'showTicket'])->whereNumber('ticket')->name('operations.tickets.show');
        Route::patch('/operations/tickets/{ticket}/statut', [\App\Http\Controllers\OperationsController::class, 'statutTicket'])->whereNumber('ticket')->name('operations.tickets.statut');
        Route::post('/operations/tickets/{ticket}/interventions', [\App\Http\Controllers\OperationsController::class, 'storeIntervention'])->whereNumber('ticket')->name('operations.interventions.store');
        Route::patch('/operations/tickets/{ticket}/interventions/{intervention}/terminer', [\App\Http\Controllers\OperationsController::class, 'terminerIntervention'])->whereNumber('ticket')->whereNumber('intervention')->name('operations.interventions.terminer');
        Route::post('/operations/maintenance', [\App\Http\Controllers\OperationsController::class, 'storePlan'])->name('operations.maintenance.store');
    });
    // ROUTES-CONTRATS-014
    Route::middleware('throttle:40,1')->group(function (): void {
        Route::get('/contrats', [\App\Http\Controllers\ContratClientController::class, 'index'])->name('contrats.index');
        Route::get('/contrats/nouveau', [\App\Http\Controllers\ContratClientController::class, 'create'])->name('contrats.create');
        Route::post('/contrats', [\App\Http\Controllers\ContratClientController::class, 'store'])->name('contrats.store');
        Route::get('/contrats/{contrat}', [\App\Http\Controllers\ContratClientController::class, 'show'])->whereNumber('contrat')->name('contrats.show');
        Route::patch('/contrats/{contrat}/statut', [\App\Http\Controllers\ContratClientController::class, 'statut'])->whereNumber('contrat')->name('contrats.statut');
        Route::post('/contrats/{contrat}/planifier', [\App\Http\Controllers\ContratClientController::class, 'planifier'])->whereNumber('contrat')->name('contrats.planifier');
        Route::patch('/contrats/{contrat}/echeances/{echeance}/preparer', [\App\Http\Controllers\ContratClientController::class, 'preparer'])->whereNumber('contrat')->whereNumber('echeance')->name('contrats.echeances.preparer');
    });
    // ROUTES-COMMERCIAL-013
    Route::middleware('throttle:50,1')->group(function (): void {
        Route::get('/commercial', [\App\Http\Controllers\CommercialController::class, 'index'])->name('commercial.index');
        Route::post('/commercial/prospects', [\App\Http\Controllers\CommercialController::class, 'storeProspect'])->name('commercial.prospects.store');
        Route::get('/commercial/prospects/{prospect}', [\App\Http\Controllers\CommercialController::class, 'showProspect'])->name('commercial.prospects.show');
        Route::put('/commercial/prospects/{prospect}', [\App\Http\Controllers\CommercialController::class, 'updateProspect'])->name('commercial.prospects.update');
        Route::post('/commercial/prospects/{prospect}/opportunites', [\App\Http\Controllers\CommercialController::class, 'storeOpportunite'])->name('commercial.opportunites.store');
        Route::get('/commercial/opportunites/{opportunite}', [\App\Http\Controllers\CommercialController::class, 'showOpportunite'])->name('commercial.opportunites.show');
        Route::put('/commercial/opportunites/{opportunite}', [\App\Http\Controllers\CommercialController::class, 'updateOpportunite'])->name('commercial.opportunites.update');
        Route::post('/commercial/opportunites/{opportunite}/activites', [\App\Http\Controllers\CommercialController::class, 'storeActivite'])->name('commercial.activites.store');
    });
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/clients', [ClientController::class, 'index'])->name('clients.index');
        Route::get('/clients/nouveau', [ClientController::class, 'create'])->name('clients.create');
        Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
        Route::get('/clients/importer', [ClientController::class, 'importer'])->name('clients.import');
        Route::post('/clients/importer', [ClientController::class, 'importerFichier'])
            ->middleware('throttle:5,1')->name('clients.import.store');
        Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
        Route::get('/clients/{client}/modifier', [ClientController::class, 'edit'])->name('clients.edit');
        Route::put('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
        // ROUTES-CLIENT-360 (LIVRAISON-012)
        Route::get('/clients/{client}/360', [\App\Http\Controllers\Client360Controller::class, 'show'])
            ->name('clients.360');
        Route::post('/clients/{client}/contacts', [\App\Http\Controllers\Client360Controller::class, 'storeContact'])
            ->middleware('throttle:20,1')->name('clients.contacts.store');
        Route::put('/clients/{client}/contacts/{contact}', [\App\Http\Controllers\Client360Controller::class, 'updateContact'])
            ->whereNumber('contact')->middleware('throttle:20,1')->name('clients.contacts.update');
        Route::post('/clients/{client}/sites', [\App\Http\Controllers\Client360Controller::class, 'storeSite'])
            ->middleware('throttle:20,1')->name('clients.sites.store');
        Route::put('/clients/{client}/sites/{site}', [\App\Http\Controllers\Client360Controller::class, 'updateSite'])
            ->whereNumber('site')->middleware('throttle:20,1')->name('clients.sites.update');
    });

    // ROUTES-FACTURES
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/factures', [FactureController::class, 'index'])->name('factures.index');
        Route::get('/factures/nouvelle', [FactureController::class, 'create'])->name('factures.create');
        Route::post('/factures', [FactureController::class, 'store'])->name('factures.store');
        Route::get('/factures/{facture}', [FactureController::class, 'show'])->name('factures.show');
        Route::get('/encaissements', [EncaissementController::class, 'index'])->name('encaissements.index');
        Route::get('/encaissements/nouveau', [EncaissementController::class, 'create'])->name('encaissements.create');
        Route::post('/encaissements', [EncaissementController::class, 'store'])->name('encaissements.store');
        Route::get('/factures-a-creer', [EncaissementController::class, 'aCreer'])->name('encaissements.a-creer');
        Route::get('/avoirs', [AvoirController::class, 'index'])->name('avoirs.index');
        Route::get('/avoirs/nouveau', [AvoirController::class, 'create'])->name('avoirs.create');
        Route::post('/avoirs', [AvoirController::class, 'store'])->name('avoirs.store');
    });
    // ROUTES-CENTRE-IMPORTS-020 : même groupe auth + MFA + lecture groupe.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/imports', [\App\Http\Controllers\CentreImport020Controller::class, 'index'])
            ->name('imports020.index');
        Route::post('/imports/charger', [\App\Http\Controllers\CentreImport020Controller::class, 'charger'])
            ->middleware('throttle:5,1')->name('imports020.charger');
        Route::get('/imports/correspondance', [\App\Http\Controllers\CentreImport020Controller::class, 'correspondance'])
            ->name('imports020.correspondance');
        Route::post('/imports/preparer', [\App\Http\Controllers\CentreImport020Controller::class, 'preparer'])
            ->middleware('throttle:5,1')->name('imports020.preparer');
        Route::get('/imports/apercu', [\App\Http\Controllers\CentreImport020Controller::class, 'apercu'])
            ->name('imports020.apercu');
        Route::post('/imports/confirmer', [\App\Http\Controllers\CentreImport020Controller::class, 'confirmer'])
            ->middleware('throttle:3,1')->name('imports020.confirmer');
    });
    // ROUTES-IMPORTS-FINANCIERS
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/imports-financiers', [ImportEcrituresController::class, 'index'])->name('imports-financiers.index');
        Route::post('/imports-financiers/apercu', [ImportEcrituresController::class, 'charger'])
            ->middleware('throttle:5,1')->name('imports-financiers.charger');
        Route::get('/imports-financiers/apercu', [ImportEcrituresController::class, 'apercu'])
            ->name('imports-financiers.apercu');
        Route::post('/imports-financiers/confirmer', [ImportEcrituresController::class, 'confirmer'])
            ->middleware('throttle:3,1')->name('imports-financiers.confirmer');
    });

    // ROUTES-RAPPROCHEMENT
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/rapprochement', [RapprochementController::class, 'index'])->name('rapprochement.index');
        Route::post('/rapprochement/comparer', [RapprochementController::class, 'comparer'])->name('rapprochement.comparer');
    });

    // ROUTES-FOURNISSEURS (LIVRAISON-007)
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/fournisseurs', [FournisseurController::class, 'index'])->name('fournisseurs.index');
        Route::get('/fournisseurs/nouvelle', [FournisseurController::class, 'create'])->name('fournisseurs.create');
        Route::post('/fournisseurs', [FournisseurController::class, 'store'])->name('fournisseurs.store');
        Route::get('/fournisseurs/{factureFournisseur}', [FournisseurController::class, 'show'])->name('fournisseurs.show');
        Route::post('/fournisseurs/{factureFournisseur}/paiements', [FournisseurController::class, 'payer'])
            ->middleware('throttle:10,1')->name('fournisseurs.payer');
    });

    // ROUTES-RECLAMATIONS (LIVRAISON-008)
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/reclamations', [ReclamationController::class, 'index'])->name('reclamations.index');
        Route::get('/reclamations/nouvelle', [ReclamationController::class, 'create'])->name('reclamations.create');
        Route::post('/reclamations', [ReclamationController::class, 'store'])
            ->middleware('throttle:10,1')->name('reclamations.store');
        Route::get('/reclamations/{reclamation}', [ReclamationController::class, 'show'])->name('reclamations.show');
        Route::put('/reclamations/{reclamation}/statut', [ReclamationController::class, 'changerStatut'])
            ->middleware('throttle:20,1')->name('reclamations.statut');
        Route::post('/reclamations/{reclamation}/echanges', [ReclamationController::class, 'ajouterEchange'])
            ->middleware('throttle:20,1')->name('reclamations.echanges.store');
    });


    // ROUTES-HOLDING (LIVRAISON-010)
    Route::get('/holding', \App\Http\Controllers\HoldingController::class)
        ->middleware('throttle:30,1')->name('holding.index');

    // ROUTES-STATISTIQUES (LIVRAISON-009)
    Route::get('/statistiques-periode', \App\Http\Controllers\StatistiquesPeriodeController::class)
        ->middleware('throttle:30,1')->name('statistiques.periode');

    // ROUTES-RECOUVREMENT
    Route::middleware('throttle:60,1')->group(function (): void {
        Route::get('/recouvrement', [RecouvrementController::class, 'index'])->name('recouvrement.index');
        Route::get('/recouvrement/rapport', [RecouvrementController::class, 'rapport'])->name('recouvrement.rapport');
        Route::get('/recouvrement/{client}', [RecouvrementController::class, 'show'])->name('recouvrement.show');
        Route::put('/recouvrement/{client}/dossier', [RecouvrementController::class, 'enregistrerDossier'])->name('recouvrement.dossier');
        Route::post('/recouvrement/{client}/actions', [RecouvrementController::class, 'enregistrerAction'])->name('recouvrement.actions.store');
    });
});
```

### FILE: tests/Unit/Resiliation021JUnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ReglesResiliation021J;
use PHPUnit\Framework\TestCase;

final class Resiliation021JUnitTest extends TestCase
{
    private function source(string $f): string { return (string)file_get_contents(dirname(__DIR__,2).'/'.$f); }

    public function test_transitions_protegees(): void
    {
        self::assertTrue(ReglesResiliation021J::transition('demande','valider'));
        self::assertTrue(ReglesResiliation021J::transition('demande','annuler'));
        self::assertTrue(ReglesResiliation021J::transition('validee','cloturer'));
        self::assertFalse(ReglesResiliation021J::transition('demande','cloturer'));
        self::assertFalse(ReglesResiliation021J::transition('cloturee','annuler'));
        self::assertFalse(ReglesResiliation021J::transition('annulee','valider'));
    }

    public function test_cle_distingue_les_sites_et_series(): void
    {
        self::assertNotSame(ReglesResiliation021J::cleMateriel(1,null,null),ReglesResiliation021J::cleMateriel(1,2,null));
        self::assertNotSame(ReglesResiliation021J::cleMateriel(1,2,'A'),ReglesResiliation021J::cleMateriel(1,2,'B'));
    }

    public function test_migration_additive_et_documents_conserves(): void
    {
        $src=$this->source('database/migrations/2026_11_01_022000_create_dossiers_resiliation_021j.php');
        self::assertStringContainsString("Schema::create('dossiers_resiliation_021j'",$src);
        self::assertStringContainsString("Schema::create('materiel_resiliation_021j'",$src);
        self::assertStringContainsString("Schema::table('echeances_contrat'",$src);
        self::assertStringContainsString('bloquee_021j',$src);
        self::assertStringNotContainsString("Schema::drop('resiliations'",$src);
    }

    public function test_stock_source_unique_et_retour_sous_verrou(): void
    {
        $s=$this->source('app/Services/StockMateriel021I.php');
        self::assertStringContainsString("DB::table('mouvements_stock')",$s);
        self::assertStringContainsString("$".'suivi021j->statut', $s);
        self::assertStringContainsString("DB::table('materiel_resiliation_021j')",$s);
        self::assertStringContainsString('lockForUpdate',$s);
        self::assertStringContainsString('quantité restant à restituer',$s);
    }

    public function test_finances_non_modifiees_par_resiliation(): void
    {
        $s=$this->source('app/Services/Resiliation021J.php');
        self::assertStringContainsString('controle_financier_effectue',$s);
        self::assertStringNotContainsString("DB::table('factures')->delete",$s);
        self::assertStringNotContainsString("DB::table('encaissements')->delete",$s);
        self::assertStringNotContainsString("DB::table('avoirs')->delete",$s);
    }

    public function test_routes_et_protection_droits(): void
    {
        $r=$this->source('routes/web.php');
        $a=$this->source('app/Support/AccesResiliation021J.php');
        self::assertStringContainsString('ROUTES-RESILIATIONS-021J',$r);
        self::assertStringContainsString('VerifierMfaFortitude::class',$r);
        self::assertStringContainsString("->name('resiliations021j.cloturer')",$r);
        self::assertStringContainsString("->name('resiliations021j.restituer')",$r);
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$a);
        self::assertStringContainsString("'direction'",$a);
    }

    public function test_deux_vues_repliables_et_sans_rubans(): void
    {
        foreach(['index','show'] as $v) {
            $s=$this->source('resources/views/resiliations021j/'.$v.'.blade.php');
            self::assertSame(1,substr_count($s,'@section('));
            self::assertSame(1,substr_count($s,'@endsection'));
            self::assertStringContainsString('<details',$s);
            self::assertStringNotContainsString('border-left:5px',$s);
        }
    }
}
```

### FILE: tests/Feature/Resiliation021JFeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Resiliation021J;
use App\Services\StockMateriel021I;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class Resiliation021JFeatureTest extends TestCase
{
    private int $s;
    private int $client;
    private int $site;
    private int $contrat;
    private int $article;
    private int $seq = 0;
    private Resiliation021J $resiliation;
    private StockMateriel021I $stock;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDatabaseName() !== 'fortitude_test') {
            throw new \LogicException('ARRÊT : tests 021-J exclusivement sur fortitude_test.');
        }
        DB::beginTransaction();
        $soc = DB::table('societes')->orderBy('id')->value('id');
        if ($soc === null) {
            for ($n=220; $n<=254; $n++) {
                if (!DB::table('societes')->where('id',$n)->exists()) {
                    DB::table('societes')->insert(['id'=>$n,'code'=>'RJ21J','nom'=>'Société test résiliation','actif'=>1]);
                    $soc=$n;
                    break;
                }
            }
            if ($soc === null) { throw new \LogicException('Aucun identifiant de société test disponible.'); }
        }
        $this->s=(int)$soc;
        $this->client=(int)DB::table('clients')->insertGetId([
            'societe_id'=>$this->s,'code'=>'RJ21-C','nom'=>'Client temporaire 021J',
        ]);
        $this->site=(int)DB::table('sites_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'code'=>'RJ21-S','nom'=>'Site temporaire 021J',
        ]);
        $this->contrat=(int)DB::table('contrats_clients')->insertGetId([
            'societe_id'=>$this->s,'client_id'=>$this->client,'site_client_id'=>$this->site,
            'reference'=>'RJ21-CONTRAT','objet'=>'Télésurveillance','statut'=>'actif',
            'date_debut'=>'2026-01-01','periodicite'=>'mensuel','montant_ht_previsionnel'=>'120000.00',
            'created_at'=>now(),'updated_at'=>now(),
        ]);
        DB::table('echeances_contrat')->insert([
            'societe_id'=>$this->s,'contrat_id'=>$this->contrat,'numero_periode'=>1,
            'date_debut_periode'=>'2026-10-01','date_fin_periode'=>'2026-10-31',
            'date_prevue'=>'2026-10-01','montant_ht_previsionnel'=>'120000.00',
        ]);
        $this->article=(int)DB::table('articles')->insertGetId([
            'societe_id'=>$this->s,'reference'=>'RJ21-MAT','designation'=>'Matériel test retour',
            'actif'=>1,'suivi_serie_021i'=>0,
        ]);
        $this->resiliation=new Resiliation021J();
        $this->stock=new StockMateriel021I();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function mouvement(string $type,string $quantite,?int $client=null,?int $site=null,?int $resiliation=null): int
    {
        $this->seq++;
        return $this->stock->mouvement($this->s,[
            'article_id'=>$this->article,'date_mouvement'=>'2026-09-01',
            'type'=>$type,'quantite'=>$quantite,'client_id'=>$client,'site_client_id_021i'=>$site,
            'resiliation_id_021i'=>$resiliation,'reference_document'=>'BON-'.$this->seq,
            'operation_uuid_021i'=>sprintf('10000000-0000-4000-8000-%012d',$this->seq),
        ],null);
    }

    private function demande(string $nature='resiliation',string $effet='2026-10-01'): int
    {
        $this->seq++;
        return $this->resiliation->creer($this->s,[
            'contrat_id'=>$this->contrat,'nature'=>$nature,'date_effet'=>$effet,
            'reference_demande'=>'RJ21-D-'.$this->seq,'motif'=>'Demande du client',
        ],null);
    }

    public function test_validation_bloque_previsions_et_fixe_le_materiel_a_restituer(): void
    {
        $this->mouvement('entree_achat','5');
        $this->mouvement('sortie_installation','3',$this->client,$this->site);
        $id=$this->demande();
        self::assertSame('actif',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut'));
        $this->resiliation->valider($this->s,$id,null);
        self::assertSame('clos',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut'));
        self::assertEquals(1,DB::table('echeances_contrat')->where('contrat_id',$this->contrat)->value('bloquee_021j'));
        $d=$this->resiliation->dossier($this->s,$id);
        self::assertSame('3.00',$this->resiliation->lignes($this->s,$d)['reste']);
        self::assertEquals(2,(float)$this->stock->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
    }

    public function test_restitution_partielle_puis_totale_et_cloture(): void
    {
        $this->mouvement('entree_achat','4');
        $this->mouvement('sortie_installation','3',$this->client,$this->site);
        $id=$this->demande();
        $this->resiliation->valider($this->s,$id,null);
        $d=$this->resiliation->dossier($this->s,$id);
        $ligne=$this->resiliation->lignes($this->s,$d)['lignes'][0];
        $this->retour($id,(int)$ligne->id,'2');
        self::assertSame('1.00',$this->resiliation->lignes($this->s,$d)['reste']);
        try { $this->resiliation->cloturer($this->s,$id,null); self::fail('La clôture aurait dû être refusée.'); }
        catch (ValidationException $e) { self::assertNotEmpty($e->errors()); }
        $this->retour($id,(int)$ligne->id,'1');
        self::assertSame('0.00',$this->resiliation->lignes($this->s,$d)['reste']);
        $this->resiliation->cloturer($this->s,$id,null);
        self::assertSame('cloturee',$this->resiliation->dossier($this->s,$id)->statut);
        self::assertEquals(4,(float)$this->stock->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
    }

    private function retour(int $id,int $ligne,string $q): void
    {
        $this->seq++;
        $this->resiliation->restituer($this->s,$id,$ligne,[
            'date_mouvement'=>'2026-10-02','quantite'=>$q,
            'reference_document'=>'PV-RETOUR-'.$this->seq,
            'operation_uuid_021i'=>sprintf('20000000-0000-4000-8000-%012d',$this->seq),
        ],null,$this->stock);
    }

    public function test_refus_de_retour_en_exces_et_retour_apres_cloture(): void
    {
        $this->mouvement('entree_achat','1');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $id=$this->demande();
        $this->resiliation->valider($this->s,$id,null);
        $d=$this->resiliation->dossier($this->s,$id);
        $ligne=$this->resiliation->lignes($this->s,$d)['lignes'][0];
        try { $this->retour($id,(int)$ligne->id,'2'); self::fail('Retour excessif accepté.'); }
        catch (ValidationException $e) { self::assertNotEmpty($e->errors()); }
        $this->retour($id,(int)$ligne->id,'1');
        $this->resiliation->cloturer($this->s,$id,null);
        $this->expectException(ValidationException::class);
        $this->retour($id,(int)$ligne->id,'1');
    }

    public function test_demande_future_ne_coupe_pas_un_contrat_actif(): void
    {
        $id=$this->demande('resiliation','2099-01-01');
        $this->expectException(ValidationException::class);
        try { $this->resiliation->valider($this->s,$id,null); }
        finally { self::assertSame('actif',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut')); }
    }

    public function test_suspension_ne_fait_pas_rentrer_le_materiel_au_depot(): void
    {
        $this->mouvement('entree_achat','1');
        $this->mouvement('sortie_installation','1',$this->client,$this->site);
        $id=$this->demande('suspension');
        $this->resiliation->valider($this->s,$id,null);
        self::assertSame('suspendu',DB::table('contrats_clients')->where('id',$this->contrat)->value('statut'));
        self::assertSame('0.00',$this->resiliation->lignes($this->s,$this->resiliation->dossier($this->s,$id))['reste']);
        self::assertEquals(0,(float)$this->stock->inventaire($this->s)->firstWhere('id',$this->article)->disponible);
    }

    public function test_vues_blade_compilees_sans_erreur_php(): void
    {
        foreach(['index','show'] as $vue) {
            $s=(string)file_get_contents(resource_path('views/resiliations021j/'.$vue.'.blade.php'));
            $php=Blade::compileString($s);
            try { eval('if(false){ ?>'.$php.'<?php }'); }
            catch(\ParseError $e) { self::fail('Compilation Blade '.$vue.': '.$e->getMessage()); }
            self::assertNotSame('',$php);
        }
    }
}
```

### FILE: phpunit.fortitude021j.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-J — Résiliations, contrats et retours">
        <file>tests/Unit/Resiliation021JUnitTest.php</file>
        <file>tests/Feature/Resiliation021JFeatureTest.php</file>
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

