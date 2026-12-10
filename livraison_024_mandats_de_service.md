# Livraison 024 — Mandats de service entre sociétés du groupe

Installation : voir GUIDE_024_MANDATS_DE_SERVICE.md.
1. `php apply_patch.php livraison_024_mandats_de_service.md`
2. `php artisan migrate`
3. `php apply_edits_024.php`
4. `php apply_nav_024.php`

### FILE: database/migrations/2026_11_02_024000_create_mandats_service_024.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mandats de service entre sociétés du groupe : la société prestataire P rend le service S à la société cliente C.
 * Les accès qui en découlent sont des lignes DÉRIVÉES de user_societes (colonne mandat_id), recalculées
 * par un service unique ; tout le code de contrôle existant continue de lire user_societes.
 */
return new class extends Migration {
    private const ROLES_ANCIENS = "'direction','comptable','recouvrement','commercial','stock','lecteur'";
    private const ROLES_NOUVEAUX = "'direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'";

    public function up(): void
    {
        Schema::create('mandats_service_024', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_prestataire_id');
            $t->unsignedTinyInteger('societe_cliente_id');
            $t->string('service', 30);
            $t->boolean('actif')->default(true);
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('revoque_par')->nullable();
            $t->dateTime('revoque_le')->nullable();
            $t->string('motif_revocation', 200)->nullable();
            $t->timestamps();
            $t->unique(['societe_prestataire_id', 'societe_cliente_id', 'service'], 'uq_024_mandat');
            $t->index(['actif', 'societe_cliente_id'], 'ix_024_actif_cliente');
            $t->foreign('societe_prestataire_id', 'fk_024_prestataire')->references('id')->on('societes');
            $t->foreign('societe_cliente_id', 'fk_024_cliente')->references('id')->on('societes');
            $t->foreign('created_by', 'fk_024_created_by')->references('id')->on('users');
            $t->foreign('revoque_par', 'fk_024_revoque_par')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE mandats_service_024 ADD CONSTRAINT chk_024_societes CHECK (societe_prestataire_id <> societe_cliente_id)');

        Schema::table('user_societes', static function (Blueprint $t): void {
            $t->unsignedBigInteger('mandat_id')->nullable();
            $t->index('mandat_id', 'ix_024_us_mandat');
            $t->foreign('mandat_id', 'fk_024_us_mandat')->references('id')->on('mandats_service_024');
        });
        DB::statement('ALTER TABLE user_societes MODIFY role ENUM('.self::ROLES_NOUVEAUX.') NOT NULL');

        Schema::table('users', static function (Blueprint $t): void {
            $t->unsignedTinyInteger('societe_appartenance_id')->nullable();
            $t->index('societe_appartenance_id', 'ix_024_users_appartenance');
            $t->foreign('societe_appartenance_id', 'fk_024_users_appartenance')->references('id')->on('societes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', static function (Blueprint $t): void {
            $t->dropForeign('fk_024_users_appartenance');
            $t->dropIndex('ix_024_users_appartenance');
            $t->dropColumn('societe_appartenance_id');
        });
        DB::table('user_societes')->where(static function ($q): void {
            $q->whereNotNull('mandat_id')->orWhereIn('role', ['juridique', 'intervenant']);
        })->delete();
        Schema::table('user_societes', static function (Blueprint $t): void {
            $t->dropForeign('fk_024_us_mandat');
            $t->dropIndex('ix_024_us_mandat');
            $t->dropColumn('mandat_id');
        });
        DB::statement('ALTER TABLE user_societes MODIFY role ENUM('.self::ROLES_ANCIENS.') NOT NULL');
        Schema::dropIfExists('mandats_service_024');
    }
};
```

### FILE: app/Support/CatalogueServices024.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Catalogue des services qu'une société du groupe peut rendre à une autre.
 * Un mandat donne, pour les rôles du service, le MÊME rôle dans la société cliente, limité aux modules listés.
 * Jamais « direction », « lecteur » ni « stock » : ces rôles restent locaux.
 */
final class CatalogueServices024
{
    public const LECTURE = 'lecture';
    public const ECRITURE = 'ecriture';

    public const SERVICES = [
        'comptabilite' => [
            'libelle' => 'Comptabilité, facturation et recouvrement',
            'roles' => ['comptable', 'recouvrement'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'catalogue' => self::LECTURE,
                'facturation' => self::ECRITURE, 'fournisseurs' => self::ECRITURE, 'tresorerie' => self::ECRITURE,
                'resultats' => self::ECRITURE, 'recouvrement' => self::ECRITURE, 'importations' => self::ECRITURE,
            ],
        ],
        'commercial' => [
            'libelle' => 'Développement commercial',
            'roles' => ['commercial'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'catalogue' => self::LECTURE,
                'commercial' => self::ECRITURE,
            ],
        ],
        'juridique' => [
            'libelle' => 'Juridique et administratif',
            'roles' => ['juridique'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'resiliations' => self::LECTURE,
                'travail' => self::ECRITURE,
            ],
        ],
        'intervention' => [
            'libelle' => 'Intervention et supervision',
            'roles' => ['intervenant'],
            'modules' => [
                'clients' => self::LECTURE, 'contrats' => self::LECTURE, 'operations' => self::ECRITURE,
                'travail' => self::ECRITURE,
            ],
        ],
    ];

    /** Rôles qui n'existent que pour un service : leur profil d'accès est fixé partout, même dans la société d'origine. */
    public const ROLES_SERVICE_SEULS = ['juridique' => 'juridique', 'intervenant' => 'intervention'];

    public static function rolesDeService(string $service): array
    {
        return self::SERVICES[$service]['roles'] ?? [];
    }

    /** @return array<string, string> module => niveau */
    public static function modules(string $service): array
    {
        return self::SERVICES[$service]['modules'] ?? [];
    }
}
```

### FILE: app/Support/AccesMandats024.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** Les mandats engagent deux sociétés : réservés à la direction groupe. */
final class AccesMandats024
{
    public static function consulter(?User $user): bool
    {
        return AccesGroupe017::consulter($user);
    }

    public static function administrer(?User $user): bool
    {
        return AccesGroupe017::administrer($user);
    }
}
```

### FILE: app/Support/ProfilsServices024.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Services\MandatsService024;
use Illuminate\Support\Facades\DB;

/**
 * Profil d'accès « service » appliqué au commutateur de modules (022), point de contrôle unique des routes métier.
 * Un accès issu d'un mandat (ou un rôle de service seul) n'ouvre QUE les modules du catalogue, en lecture ou écriture.
 * Retourne null quand l'utilisateur a un rôle local classique : la logique historique s'applique alors telle quelle.
 */
final class ProfilsServices024
{
    public static function decision(User $user, int $societe, string $module, bool $ecriture): ?bool
    {
        if (! MandatsService024::installe()) {
            return null;
        }
        $lignes = DB::table('user_societes as us')
            ->leftJoin('mandats_service_024 as m', 'm.id', '=', 'us.mandat_id')
            ->where('us.user_id', $user->id)->where('us.societe_id', $societe)
            ->get(['us.role', 'us.mandat_id', 'm.actif as mandat_actif', 'm.service as mandat_service']);
        if ($lignes->isEmpty()) {
            return null;
        }
        $profils = [];
        foreach ($lignes as $ligne) {
            if ($ligne->mandat_id === null) {
                $service = CatalogueServices024::ROLES_SERVICE_SEULS[$ligne->role] ?? null;
                if ($service === null) {
                    return null; // rôle local classique : comportement historique.
                }
                $profils[$service][] = (string) $ligne->role;
            } elseif ((bool) $ligne->mandat_actif) {
                $profils[(string) $ligne->mandat_service][] = (string) $ligne->role;
            }
        }
        if ($profils === []) {
            return false; // uniquement des accès de mandats révoqués.
        }
        $roles = [];
        foreach ($profils as $service => $rolesService) {
            $niveau = CatalogueServices024::modules((string) $service)[$module] ?? null;
            if ($niveau === null || ($niveau === CatalogueServices024::LECTURE && $ecriture)) {
                continue;
            }
            $roles = array_merge($roles, $rolesService);
        }
        if ($roles === []) {
            return false;
        }
        $roles = array_values(array_unique($roles));
        $restrictions = DB::table('restrictions_roles_modules_022')
            ->where('societe_id', $societe)->where('module', $module)
            ->whereIn('role', $roles)->pluck('restriction', 'role')->all();
        foreach ($roles as $role) {
            $restriction = $restrictions[$role] ?? 'heritage';
            if ($restriction === 'heritage' || ($restriction === 'lecture' && ! $ecriture)) {
                return true;
            }
        }
        return false;
    }
}
```

### FILE: app/Services/MandatsService024.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesMandats024;
use App\Support\CatalogueServices024;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Mandats de service entre sociétés. Les accès dérivés sont des lignes user_societes portant mandat_id,
 * recalculées EN ENTIER par synchroniser() : un seul algorithme, donc aucun état intermédiaire incohérent.
 * Règles : P → C pour le service S donne à chaque collaborateur de P (société d'appartenance = P) le même rôle
 * dans C, pour les rôles du service qu'il détient DIRECTEMENT dans P. Aucune propagation en chaîne.
 */
final class MandatsService024
{
    private const MANDATS = 'mandats_service_024';

    public static function installe(): bool
    {
        $attributs = request()->attributes;
        if ($attributs->has('m24.installe')) {
            return (bool) $attributs->get('m24.installe');
        }
        $ok = Schema::hasTable(self::MANDATS)
            && Schema::hasColumn('user_societes', 'mandat_id')
            && Schema::hasColumn('users', 'societe_appartenance_id');
        $attributs->set('m24.installe', $ok);
        return $ok;
    }

    public function creer(User $acteur, int $prestataire, int $cliente, string $service): int
    {
        abort_unless(AccesMandats024::administrer($acteur), 403);
        abort_unless(self::installe(), 503, 'Migration 024 non appliquée.');
        if ($prestataire === $cliente) {
            throw ValidationException::withMessages(['societe_cliente_id' => 'La société prestataire et la cliente doivent être différentes.']);
        }
        if (! array_key_exists($service, CatalogueServices024::SERVICES)) {
            throw ValidationException::withMessages(['service' => 'Service inconnu.']);
        }
        return DB::transaction(function () use ($acteur, $prestataire, $cliente, $service): int {
            $actives = DB::table('societes')->whereIn('id', [$prestataire, $cliente])
                ->where('actif', 1)->lockForUpdate()->pluck('id')->all();
            if (count($actives) !== 2) {
                throw ValidationException::withMessages(['societe_prestataire_id' => 'Les deux sociétés doivent exister et être actives.']);
            }
            $existant = DB::table(self::MANDATS)->where('societe_prestataire_id', $prestataire)
                ->where('societe_cliente_id', $cliente)->where('service', $service)->lockForUpdate()->first();
            if ($existant !== null && (bool) $existant->actif) {
                throw ValidationException::withMessages(['service' => 'Ce mandat est déjà actif.']);
            }
            if ($existant !== null) {
                $id = (int) $existant->id;
                DB::table(self::MANDATS)->where('id', $id)->update([
                    'actif' => 1, 'revoque_par' => null, 'revoque_le' => null,
                    'motif_revocation' => null, 'updated_at' => now(),
                ]);
                $action = 'update';
            } else {
                $id = (int) DB::table(self::MANDATS)->insertGetId([
                    'societe_prestataire_id' => $prestataire, 'societe_cliente_id' => $cliente,
                    'service' => $service, 'actif' => 1, 'created_by' => $acteur->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                $action = 'create';
            }
            $apres = ['prestataire' => $prestataire, 'cliente' => $cliente, 'service' => $service, 'actif' => 1];
            foreach ([$prestataire, $cliente] as $societe) {
                $this->auditer($acteur->id, $societe, self::MANDATS, $id, $action,
                    $action === 'update' ? ['actif' => 0] : null, $apres);
            }
            $this->synchroniser($acteur);
            return $id;
        });
    }

    public function revoquer(User $acteur, int $id, string $motif): void
    {
        abort_unless(AccesMandats024::administrer($acteur), 403);
        abort_unless(self::installe(), 503, 'Migration 024 non appliquée.');
        $motif = trim($motif);
        if (mb_strlen($motif) < 5) {
            throw ValidationException::withMessages(['motif' => 'Motif de révocation obligatoire (5 caractères minimum).']);
        }
        DB::transaction(function () use ($acteur, $id, $motif): void {
            $mandat = DB::table(self::MANDATS)->where('id', $id)->lockForUpdate()->first();
            abort_if($mandat === null || ! (bool) $mandat->actif, 404);
            DB::table(self::MANDATS)->where('id', $id)->update([
                'actif' => 0, 'revoque_par' => $acteur->id, 'revoque_le' => now(),
                'motif_revocation' => mb_substr($motif, 0, 200), 'updated_at' => now(),
            ]);
            foreach ([(int) $mandat->societe_prestataire_id, (int) $mandat->societe_cliente_id] as $societe) {
                $this->auditer($acteur->id, $societe, self::MANDATS, $id, 'update',
                    ['actif' => 1], ['actif' => 0, 'motif' => mb_substr($motif, 0, 200)]);
            }
            $this->synchroniser($acteur);
        });
    }

    public function definirAppartenance(User $acteur, int $userId, ?int $societeId): void
    {
        abort_unless(AccesMandats024::administrer($acteur), 403);
        abort_unless(self::installe(), 503, 'Migration 024 non appliquée.');
        DB::transaction(function () use ($acteur, $userId, $societeId): void {
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if ($user === null || ! (bool) $user->actif) {
                throw ValidationException::withMessages(['utilisateur' => 'Utilisateur introuvable ou inactif.']);
            }
            if ($societeId !== null && ! DB::table('societes')->where('id', $societeId)->where('actif', 1)->exists()) {
                throw ValidationException::withMessages(['societe_id' => 'Société introuvable ou inactive.']);
            }
            $avant = $user->societe_appartenance_id === null ? null : (int) $user->societe_appartenance_id;
            if ($avant === $societeId) {
                return;
            }
            DB::table('users')->where('id', $userId)->update(['societe_appartenance_id' => $societeId]);
            foreach (array_unique(array_filter([$avant, $societeId], static fn ($v) => $v !== null)) as $societe) {
                $this->auditer($acteur->id, (int) $societe, 'users', $userId, 'update',
                    ['societe_appartenance_id' => $avant], ['societe_appartenance_id' => $societeId]);
            }
            $this->synchroniser($acteur);
        });
    }

    /** Recalcule tous les accès dérivés. Idempotent. @return array{ajoutes:int, retires:int} */
    public function synchroniser(?User $acteur = null): array
    {
        if (! self::installe()) {
            return ['ajoutes' => 0, 'retires' => 0];
        }
        return DB::transaction(function () use ($acteur): array {
            [$desire, $courant] = $this->calculer(true);
            $diff = $this->diff($desire, $courant);
            $acteurId = $acteur?->id;
            foreach ($diff['a_retirer'] as $l) {
                DB::table('user_societes')->where('user_id', $l['user_id'])->where('societe_id', $l['societe_id'])
                    ->where('role', $l['role'])->where('mandat_id', $l['mandat_id'])->delete();
                $this->auditer($acteurId, $l['societe_id'], 'user_societes', $l['user_id'], 'delete',
                    $this->detail($l), null);
            }
            foreach ($diff['a_ajouter'] as $l) {
                DB::table('user_societes')->insertOrIgnore([
                    'user_id' => $l['user_id'], 'societe_id' => $l['societe_id'],
                    'role' => $l['role'], 'mandat_id' => $l['mandat_id'],
                ]);
                $this->auditer($acteurId, $l['societe_id'], 'user_societes', $l['user_id'], 'create',
                    null, $this->detail($l));
            }
            return ['ajoutes' => count($diff['a_ajouter']), 'retires' => count($diff['a_retirer'])];
        });
    }

    /** Nombre d'écarts entre les accès dérivés attendus et ceux en base (0 = synchronisé). */
    public function ecarts(): int
    {
        if (! self::installe()) {
            return 0;
        }
        [$desire, $courant] = $this->calculer(false);
        $diff = $this->diff($desire, $courant);
        return count($diff['a_retirer']) + count($diff['a_ajouter']);
    }

    public function liste(): array
    {
        return DB::table(self::MANDATS.' as m')
            ->join('societes as p', 'p.id', '=', 'm.societe_prestataire_id')
            ->join('societes as c', 'c.id', '=', 'm.societe_cliente_id')
            ->orderByDesc('m.actif')->orderByDesc('m.id')
            ->selectRaw('m.id, m.service, m.actif, m.motif_revocation, p.nom AS prestataire, c.nom AS cliente, '
                .'(SELECT COUNT(*) FROM user_societes us WHERE us.mandat_id = m.id) AS acces')
            ->get()->all();
    }

    public function derives(): array
    {
        return DB::table('user_societes as us')
            ->join('users as u', 'u.id', '=', 'us.user_id')
            ->join(self::MANDATS.' as m', 'm.id', '=', 'us.mandat_id')
            ->join('societes as p', 'p.id', '=', 'm.societe_prestataire_id')
            ->join('societes as c', 'c.id', '=', 'us.societe_id')
            ->orderBy('c.nom')->orderBy('u.nom')->orderBy('us.role')->limit(500)
            ->get(['u.nom as utilisateur', 'us.role', 'm.service', 'p.nom as prestataire', 'c.nom as cliente'])->all();
    }

    public function collaborateurs(): array
    {
        return DB::table('users as u')->leftJoin('societes as s', 's.id', '=', 'u.societe_appartenance_id')
            ->where('u.actif', 1)->orderBy('u.nom')->limit(300)
            ->get(['u.id', 'u.nom', 'u.email', 'u.societe_appartenance_id', 's.nom as societe'])->all();
    }

    /** @return array{0: array<string, array>, 1: array<string, int>} */
    private function calculer(bool $verrou): array
    {
        $mandats = DB::table(self::MANDATS.' as m')
            ->join('societes as p', 'p.id', '=', 'm.societe_prestataire_id')
            ->join('societes as c', 'c.id', '=', 'm.societe_cliente_id')
            ->where('m.actif', 1)->where('p.actif', 1)->where('c.actif', 1)->orderBy('m.id')
            ->get(['m.id', 'm.societe_prestataire_id as p', 'm.societe_cliente_id as c', 'm.service']);
        $desire = [];
        foreach ($mandats as $m) {
            $roles = CatalogueServices024::rolesDeService((string) $m->service);
            if ($roles === []) {
                continue;
            }
            $lignes = DB::table('user_societes as us')->join('users as u', 'u.id', '=', 'us.user_id')
                ->where('us.societe_id', $m->p)->whereNull('us.mandat_id')->whereIn('us.role', $roles)
                ->where('u.actif', 1)->where('u.societe_appartenance_id', $m->p)
                ->get(['us.user_id', 'us.role']);
            foreach ($lignes as $l) {
                $cle = $l->user_id.'|'.$m->c.'|'.$l->role;
                $desire[$cle] ??= ['user_id' => (int) $l->user_id, 'societe_id' => (int) $m->c,
                    'role' => (string) $l->role, 'mandat_id' => (int) $m->id];
            }
        }
        $requete = DB::table('user_societes')->whereNotNull('mandat_id');
        if ($verrou) {
            $requete->lockForUpdate();
        }
        $courant = [];
        foreach ($requete->get() as $l) {
            $courant[$l->user_id.'|'.$l->societe_id.'|'.$l->role] = (int) $l->mandat_id;
        }
        return [$desire, $courant];
    }

    private function diff(array $desire, array $courant): array
    {
        $retirer = [];
        foreach ($courant as $cle => $mandatId) {
            if (! isset($desire[$cle]) || $desire[$cle]['mandat_id'] !== $mandatId) {
                [$u, $s, $r] = explode('|', (string) $cle, 3);
                $retirer[] = ['user_id' => (int) $u, 'societe_id' => (int) $s, 'role' => $r, 'mandat_id' => $mandatId];
            }
        }
        $ajouter = [];
        foreach ($desire as $cle => $l) {
            if (isset($courant[$cle]) && $courant[$cle] === $l['mandat_id']) {
                continue;
            }
            // Un rôle local direct identique prime : on ne crée pas de doublon dérivé.
            $direct = DB::table('user_societes')->where('user_id', $l['user_id'])->where('societe_id', $l['societe_id'])
                ->where('role', $l['role'])->whereNull('mandat_id')->exists();
            if (! $direct) {
                $ajouter[] = $l;
            }
        }
        return ['a_retirer' => $retirer, 'a_ajouter' => $ajouter];
    }

    private function detail(array $l): array
    {
        return ['user_id' => $l['user_id'], 'societe_id' => $l['societe_id'], 'role' => $l['role'],
            'origine' => 'mandat', 'mandat_id' => $l['mandat_id']];
    }

    private function auditer(?int $acteurId, int $societe, string $table, int $id, string $action, ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $acteurId, 'table_name' => $table,
            'row_id' => $id, 'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
```

### FILE: app/Services/GouvernanceGroupe017.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/** Actions atomiques : aucune modification aux tables financières, aucun accès groupe attribué. */
final class GouvernanceGroupe017
{
    public function creerSocieteInactive(User $acteur, array $donnees): int
    {
        return DB::transaction(function () use ($acteur, $donnees): int {
            $id = (int) DB::table('societes')->insertGetId([
                'code' => strtoupper(trim($donnees['code'])),
                'nom' => trim($donnees['nom']),
                'devise' => 'MGA',
                // Les paramètres légaux/fiscaux doivent être validés avant activation.
                'actif' => 0,
            ]);
            $this->auditer($acteur, $id, 'societes', $id, 'create', null, [
                'code' => strtoupper(trim($donnees['code'])),
                'nom' => trim($donnees['nom']),
                'actif' => 0,
            ]);
            return $id;
        });
    }

    public function attribuerRoleLocal(User $acteur, int $societe, int $userId, string $role): void
    {
        DB::transaction(function () use ($acteur, $societe, $userId, $role): void {
            $societeLigne = DB::table('societes')->where('id', $societe)->lockForUpdate()->first();
            if ($societeLigne === null) {
                abort(404);
            }
            $user = DB::table('users')->where('id', $userId)->lockForUpdate()->first();
            if ($user === null || ! $user->actif) {
                throw ValidationException::withMessages(['user_id' => 'Utilisateur introuvable ou inactif.']);
            }
            $ligne = DB::table('user_societes')->where('societe_id', $societe)
                ->where('user_id', $userId)->where('role', $role)->first();
            $mandats = $this->mandatsInstalles();
            $derive = $ligne !== null && $mandats && $ligne->mandat_id !== null;
            if ($ligne !== null && ! $derive) {
                throw ValidationException::withMessages(['role' => 'Ce rôle local est déjà attribué.']);
            }
            if ($derive) {
                // Un rôle local explicite remplace l'accès dérivé : il survivra à la révocation du mandat.
                DB::table('user_societes')->where('societe_id', $societe)
                    ->where('user_id', $userId)->where('role', $role)->update(['mandat_id' => null]);
                $this->auditer($acteur, $societe, 'user_societes', $userId, 'update',
                    ['role' => $role, 'origine' => 'mandat'], ['role' => $role, 'origine' => 'local']);
            } else {
                DB::table('user_societes')->insert([
                    'societe_id' => $societe, 'user_id' => $userId, 'role' => $role,
                ]);
                $this->auditer($acteur, $societe, 'user_societes', $userId, 'create', null, [
                    'user_id' => $userId, 'societe_id' => $societe, 'role' => $role,
                ]);
            }
            $this->synchroniserMandats($acteur);
        });
    }

    public function retirerRoleLocal(User $acteur, int $societe, int $userId, string $role): void
    {
        DB::transaction(function () use ($acteur, $societe, $userId, $role): void {
            if (! DB::table('societes')->where('id', $societe)->lockForUpdate()->exists()) {
                abort(404);
            }
            $ligne = DB::table('user_societes')->where('societe_id', $societe)
                ->where('user_id', $userId)->where('role', $role)->first();
            if ($ligne === null) {
                abort(404);
            }
            if ($this->mandatsInstalles() && $ligne->mandat_id !== null) {
                throw ValidationException::withMessages([
                    'role' => 'Accès dérivé d’un mandat de service : révoquez le mandat correspondant.',
                ]);
            }
            // Une société active ne peut perdre son dernier directeur local actif.
            if ($role === 'direction') {
                $actif = DB::table('societes')->where('id', $societe)->value('actif');
                if ((bool) $actif) {
                    $nombre = DB::table('user_societes as a')
                        ->join('users as u', 'u.id', '=', 'a.user_id')
                        ->where('a.societe_id', $societe)->where('a.role', 'direction')
                        ->where('u.actif', 1)->count();
                    $cibleActive = DB::table('users')->where('id', $userId)->value('actif');
                    if ($cibleActive && $nombre <= 1) {
                        throw ValidationException::withMessages([
                            'role' => 'Dernière direction locale active : affectez un autre directeur avant la révocation.',
                        ]);
                    }
                }
            }
            DB::table('user_societes')->where('societe_id', $societe)
                ->where('user_id', $userId)->where('role', $role)->delete();
            $this->auditer($acteur, $societe, 'user_societes', $userId, 'delete', [
                'user_id' => $userId, 'societe_id' => $societe, 'role' => $role,
            ], null);
            $this->synchroniserMandats($acteur);
        });
    }

    private function mandatsInstalles(): bool
    {
        return Schema::hasTable('mandats_service_024') && Schema::hasColumn('user_societes', 'mandat_id');
    }

    /** Un rôle local direct modifié peut ouvrir ou fermer des accès dérivés chez les sociétés clientes. */
    private function synchroniserMandats(User $acteur): void
    {
        if ($this->mandatsInstalles()) {
            app(MandatsService024::class)->synchroniser($acteur);
        }
    }

    private function auditer(User $acteur, int $societe, string $table, int $id,
        string $action, ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => $acteur->id,
            'table_name' => $table,
            'row_id' => $id,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
```

### FILE: app/Http/Requests/CreerMandatService024Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesMandats024;
use App\Support\CatalogueServices024;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreerMandatService024Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesMandats024::administrer($this->user());
    }

    public function rules(): array
    {
        return [
            'societe_prestataire_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'societe_cliente_id' => ['required', 'integer', 'different:societe_prestataire_id', Rule::exists('societes', 'id')],
            'service' => ['required', Rule::in(array_keys(CatalogueServices024::SERVICES))],
        ];
    }

    public function messages(): array
    {
        return ['societe_cliente_id.different' => 'La société prestataire et la cliente doivent être différentes.'];
    }
}
```

### FILE: app/Http/Requests/RevoquerMandatService024Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesMandats024;
use Illuminate\Foundation\Http\FormRequest;

final class RevoquerMandatService024Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesMandats024::administrer($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200']];
    }
}
```

### FILE: app/Http/Requests/DefinirAppartenance024Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesMandats024;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class DefinirAppartenance024Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesMandats024::administrer($this->user());
    }

    public function rules(): array
    {
        return ['societe_id' => ['nullable', 'integer', Rule::exists('societes', 'id')]];
    }
}
```

### FILE: app/Http/Controllers/MandatsService024Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CreerMandatService024Request;
use App\Http\Requests\DefinirAppartenance024Request;
use App\Http\Requests\RevoquerMandatService024Request;
use App\Services\MandatsService024;
use App\Support\AccesMandats024;
use App\Support\CatalogueServices024;
use App\Support\ModulesSocietes022;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class MandatsService024Controller extends Controller
{
    public function index(Request $request, MandatsService024 $service): View
    {
        abort_unless(AccesMandats024::consulter($request->user()), 403);
        $installe = MandatsService024::installe();
        $peutEcrire = $installe && AccesMandats024::administrer($request->user());
        return view('mandats024.index', [
            'installe' => $installe,
            'peutEcrire' => $peutEcrire,
            'mandats' => $installe ? $service->liste() : [],
            'societes' => DB::table('societes')->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']),
            'services' => CatalogueServices024::SERVICES,
            'modules' => ModulesSocietes022::MODULES,
            'collaborateurs' => $peutEcrire ? $service->collaborateurs() : [],
            'derives' => $peutEcrire ? $service->derives() : [],
            'ecarts' => $peutEcrire ? $service->ecarts() : 0,
        ]);
    }

    public function store(CreerMandatService024Request $request, MandatsService024 $service): RedirectResponse
    {
        $d = $request->validated();
        $service->creer($request->user(), (int) $d['societe_prestataire_id'], (int) $d['societe_cliente_id'], (string) $d['service']);
        return redirect()->route('mandats024.index')->with('succes', 'Mandat de service enregistré, accès dérivés synchronisés.');
    }

    public function revoquer(RevoquerMandatService024Request $request, int $mandat, MandatsService024 $service): RedirectResponse
    {
        $service->revoquer($request->user(), $mandat, (string) $request->validated('motif'));
        return redirect()->route('mandats024.index')->with('succes', 'Mandat révoqué, accès dérivés retirés.');
    }

    public function appartenance(DefinirAppartenance024Request $request, int $utilisateur, MandatsService024 $service): RedirectResponse
    {
        $societe = $request->validated('societe_id');
        $service->definirAppartenance($request->user(), $utilisateur, $societe === null || $societe === '' ? null : (int) $societe);
        return redirect()->route('mandats024.index')->with('succes', 'Société d’appartenance enregistrée.');
    }

    public function synchroniser(Request $request, MandatsService024 $service): RedirectResponse
    {
        abort_unless(AccesMandats024::administrer($request->user()), 403);
        $r = $service->synchroniser($request->user());
        return redirect()->route('mandats024.index')
            ->with('succes', sprintf('Synchronisation terminée : %d accès ajouté(s), %d retiré(s).', $r['ajoutes'], $r['retires']));
    }
}
```

### FILE: app/Console/Commands/SynchroniserMandatsFortitude.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MandatsService024;
use Illuminate\Console\Command;

final class SynchroniserMandatsFortitude extends Command
{
    protected $signature = 'fortitude:synchroniser-mandats {--simuler : Affiche les écarts sans rien modifier}';
    protected $description = 'Recalcule les accès dérivés des mandats de service entre sociétés du groupe.';

    public function handle(MandatsService024 $service): int
    {
        if (! MandatsService024::installe()) {
            $this->error('Migration 024 non appliquée.');
            return self::FAILURE;
        }
        if ($this->option('simuler')) {
            $n = $service->ecarts();
            $this->line($n === 0 ? 'Aucun écart : accès dérivés synchronisés.' : "Écarts détectés : $n (lancer sans --simuler pour corriger).");
            return $n === 0 ? self::SUCCESS : self::FAILURE;
        }
        $r = $service->synchroniser(null);
        $this->info(sprintf('Synchronisation : %d ajouté(s), %d retiré(s).', $r['ajoutes'], $r['retires']));
        return self::SUCCESS;
    }
}
```

### FILE: routes/mandats024.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\MandatsService024Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:30,1'])
    ->prefix('groupe/mandats')->name('mandats024.')->group(function (): void {
        Route::get('/', [MandatsService024Controller::class, 'index'])->name('index');
        Route::post('/', [MandatsService024Controller::class, 'store'])->name('store');
        Route::post('/synchroniser', [MandatsService024Controller::class, 'synchroniser'])->name('synchroniser');
        Route::patch('/utilisateurs/{utilisateur}/appartenance', [MandatsService024Controller::class, 'appartenance'])
            ->whereNumber('utilisateur')->name('appartenance');
        Route::patch('/{mandat}/revoquer', [MandatsService024Controller::class, 'revoquer'])
            ->whereNumber('mandat')->name('revoquer');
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
            // Routes de groupe (023 refacturation interne, 024 mandats de service), chargées si présentes.
            foreach (['refacturation023.php', 'mandats024.php'] as $fichier) {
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

### FILE: resources/views/mandats024/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Mandats de service')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude024.css') }}">
<main class="m24-page">
    <h1>Mandats de service entre sociétés</h1>
    <p class="m24-note">Un mandat dit : la société prestataire rend un service à la société cliente. Les collaborateurs de la prestataire (société d’appartenance renseignée) reçoivent alors, chez la cliente, le même rôle que celui qu’ils détiennent directement chez la prestataire, limité aux modules du service. Aucun mandat ne donne la direction, le stock ni la lecture générale, et un mandat ne se propage jamais de société en société. Les rôles de direction ne sont pas couverts : attribuez explicitement le rôle de fonction (par exemple comptable) aux responsables concernés.</p>
    @if(session('succes'))<p role="status" class="m24-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="m24-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if(! $installe)
        <p role="alert" class="m24-err">La migration 024 n’est pas appliquée : exécutez <code>php artisan migrate</code>.</p>
    @else

    <section class="m24-panel">
        <h2>Catalogue des services</h2>
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Service</th><th>Rôles donnés</th><th>Modules accessibles</th></tr></thead>
            <tbody>
            @foreach($services as $code => $s)
                <tr><td>{{ $s['libelle'] }}</td><td>{{ implode(', ', $s['roles']) }}</td>
                    <td>@foreach($s['modules'] as $module => $niveau){{ $modules[$module] ?? $module }} ({{ $niveau === 'lecture' ? 'lecture' : 'écriture' }})@if(! $loop->last) · @endif @endforeach</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="m24-panel">
        <h2>Mandats</h2>
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Prestataire</th><th>Cliente</th><th>Service</th><th>Accès dérivés</th><th>Statut</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($mandats as $m)
                <tr class="{{ $m->actif ? '' : 'm24-revoque' }}">
                    <td>{{ $m->prestataire }}</td><td>{{ $m->cliente }}</td>
                    <td>{{ $services[$m->service]['libelle'] ?? $m->service }}</td>
                    <td>{{ $m->acces }}</td>
                    <td>{{ $m->actif ? 'Actif' : 'Révoqué' }}@if($m->motif_revocation)<br><small>{{ $m->motif_revocation }}</small>@endif</td>
                    @if($peutEcrire)
                    <td>@if($m->actif)
                        <form method="POST" action="{{ route('mandats024.revoquer', $m->id) }}" class="m24-inline">
                            @csrf @method('PATCH')
                            <input type="text" name="motif" minlength="5" maxlength="200" placeholder="Motif de révocation" aria-label="Motif de révocation du mandat {{ $m->id }}" required>
                            <button type="submit">Révoquer</button>
                        </form>@endif</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 6 : 5 }}">Aucun mandat.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    @if($peutEcrire)
    <section class="m24-panel">
        <h2>Nouveau mandat</h2>
        <form method="POST" action="{{ route('mandats024.store') }}" class="m24-form">
            @csrf
            <label>Société prestataire
                <select name="societe_prestataire_id" required><option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_prestataire_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Société cliente
                <select name="societe_cliente_id" required><option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_cliente_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Service
                <select name="service" required>
                    @foreach($services as $code => $s)<option value="{{ $code }}" @selected(old('service') === $code)>{{ $s['libelle'] }}</option>@endforeach
                </select></label>
            <button type="submit">Créer le mandat</button>
        </form>
    </section>

    <section class="m24-panel">
        <h2>Société d’appartenance des collaborateurs</h2>
        <p class="m24-note">Seuls les collaborateurs dont la société d’appartenance est la prestataire reçoivent des accès dérivés.</p>
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Collaborateur</th><th>E-mail</th><th>Société d’appartenance</th></tr></thead>
            <tbody>
            @foreach($collaborateurs as $u)
                <tr><td>{{ $u->nom }}</td><td>{{ $u->email }}</td>
                    <td><form method="POST" action="{{ route('mandats024.appartenance', $u->id) }}" class="m24-inline">
                        @csrf @method('PATCH')
                        <select name="societe_id" aria-label="Société d’appartenance de {{ $u->nom }}">
                            <option value="">Aucune</option>
                            @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) $u->societe_appartenance_id === (int) $s->id)>{{ $s->nom }}</option>@endforeach
                        </select>
                        <button type="submit">Enregistrer</button>
                    </form></td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="m24-panel">
        <h2>Accès dérivés effectifs</h2>
        @if($ecarts > 0)
        <p role="alert" class="m24-err">{{ $ecarts }} écart(s) détecté(s) entre les accès attendus et ceux en base.
            <form method="POST" action="{{ route('mandats024.synchroniser') }}" class="m24-inline">@csrf<button type="submit">Resynchroniser</button></form></p>
        @endif
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Collaborateur</th><th>Société d’origine</th><th>Société d’accueil</th><th>Rôle</th><th>Service</th></tr></thead>
            <tbody>
            @forelse($derives as $d)
                <tr><td>{{ $d->utilisateur }}</td><td>{{ $d->prestataire }}</td><td>{{ $d->cliente }}</td>
                    <td>{{ $d->role }}</td><td>{{ $services[$d->service]['libelle'] ?? $d->service }}</td></tr>
            @empty
                <tr><td colspan="5">Aucun accès dérivé.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    @endif
    @endif
</main>
@endsection
```

### FILE: public/css/fortitude024.css | MODE: create
```css
/* Mandats de service. */
.m24-page{max-width:1250px;margin:auto;padding:25px 20px 60px;color:#253346}
.m24-page h1{font-size:1.65rem;margin:0 0 8px;font-weight:760}
.m24-note{color:#59687b;font-size:.91rem;line-height:1.55}
.m24-ok{background:#e8f5ec;border:1px solid #b9dcc4;border-radius:7px;padding:10px 13px}
.m24-err{background:#fdecec;border:1px solid #f0bcbc;border-radius:7px;padding:8px 13px}
.m24-err p{margin:4px 0}
.m24-panel{background:#fff;border:1px solid #dde2e7;border-radius:9px;padding:18px;margin-top:17px}
.m24-inline{display:flex;gap:9px;align-items:center;flex-wrap:wrap}
.m24-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;align-items:end}
.m24-form label{display:flex;flex-direction:column;gap:5px;font-size:.88rem;font-weight:600}
.m24-wide{grid-column:1/-1}
.m24-page input,.m24-page select{border:1px solid #ccd5dc;border-radius:6px;padding:8px;background:#fff;color:#253346;max-width:100%}
.m24-page button{border:1px solid #233852;background:#243e61;color:#fff;border-radius:6px;padding:8px 12px;cursor:pointer}
.m24-scroll{overflow-x:auto}
.m24-table{width:100%;border-collapse:collapse;margin-top:12px;font-size:.9rem}
.m24-table td,.m24-table th{border-bottom:1px solid #e9ecef;padding:10px;text-align:left}
.m24-table th{color:#607083;font-size:.78rem;text-transform:uppercase;letter-spacing:.025em}
.m24-table tfoot th{color:#253346;font-size:.9rem;border-top:2px solid #cfd6dd}
.m24-revoque{opacity:.55;text-decoration:line-through}
.m24-revoque td:last-child{text-decoration:none}
@media(max-width:720px){.m24-page{padding:16px 10px}}
```

### FILE: apply_edits_024.php | MODE: create
```php
<?php
declare(strict_types=1);
/**
 * Modifications ciblées de fichiers existants pour la livraison 024.
 * - Validation de TOUTES les ancres avant la moindre écriture (tout ou rien).
 * - Idempotent : une modification déjà présente est ignorée.
 * - Compatible LF, CRLF et fins de ligne mélangées dans un même fichier. Sauvegarde dans .fortitude_backups/edits024_<horodatage>/.
 * À lancer APRÈS « php artisan migrate ».
 */
$edits = [
    ['app/Support/ModulesSocietes022.php', "'lecteur','juridique'",
        "public const ROLES = ['direction','comptable','recouvrement','commercial','stock','lecteur'];",
        "public const ROLES = ['direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'];"],
    ['app/Support/ModulesSocietes022.php', 'ProfilsServices024::decision',
        "        \$roles = DB::table('user_societes')->where('user_id', \$user->id)\n            ->where('societe_id', \$societe)->pluck('role')->all();\n        if (\$roles === []) {",
        "        // 024 : accès issus d'un mandat ou rôle de service seul = profil limité aux modules du catalogue.\n        \$profil = ProfilsServices024::decision(\$user, \$societe, \$module, \$ecriture);\n        if (\$profil !== null) {\n            return \$profil;\n        }\n        \$roles = DB::table('user_societes')->where('user_id', \$user->id)\n            ->where('societe_id', \$societe)->pluck('role')->all();\n        if (\$roles === []) {"],
    ['app/Http/Controllers/GouvernanceGroupe017Controller.php', "'lecteur', 'juridique'",
        "private const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur'];",
        "private const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur', 'juridique', 'intervenant'];"],
    ['resources/views/groupe017/index.blade.php', "'lecteur','juridique'",
        "@foreach(['direction','comptable','recouvrement','commercial','stock','lecteur'] as \$role)",
        "@foreach(['direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'] as \$role)"],
    ['app/Support/AccesOperations.php', "'direction', 'stock', 'intervenant'",
        "->where('user_id', \$user->id)->whereIn('role', ['direction', 'stock'])->exists();",
        "->where('user_id', \$user->id)->whereIn('role', ['direction', 'stock', 'intervenant'])->exists();"],
    ['app/Support/AccesTravail018.php', "'stock', 'juridique', 'intervenant'",
        "|| self::roleLocal(\$user, ['direction', 'comptable', 'commercial', 'recouvrement', 'stock']);",
        "|| self::roleLocal(\$user, ['direction', 'comptable', 'commercial', 'recouvrement', 'stock', 'juridique', 'intervenant']);"],
    ['app/Support/AccesResiliation021J.php', "self::role(\$user, ['juridique'])",
        "return AccesStock021I::voir(\$user);",
        "return AccesStock021I::voir(\$user) || self::role(\$user, ['juridique']);"],
    ['app/Support/AccesMfa.php', 'MandatsService024::installe()',
        "        return DB::table('user_societes')\n            ->where('user_id', \$user->id)\n            ->whereIn('role', ['direction', 'comptable'])\n            ->exists();",
        "        // 024 : tout accès issu d'un mandat (accès à une autre société) exige la double authentification.\n        \$mandats = \\App\\Services\\MandatsService024::installe();\n\n        return DB::table('user_societes')\n            ->where('user_id', \$user->id)\n            ->where(static function (\$q) use (\$mandats): void {\n                \$q->whereIn('role', ['direction', 'comptable']);\n                if (\$mandats) {\n                    \$q->orWhereNotNull('mandat_id');\n                }\n            })\n            ->exists();"],
    ['tests/Unit/ModulesSocietes022UnitTest.php', 'assertCount(8, ModulesSocietes022::ROLES)',
        "self::assertCount(6, ModulesSocietes022::ROLES);",
        "self::assertCount(8, ModulesSocietes022::ROLES); // 024 : + juridique, intervenant"],
    // Optionnel : rend au compteur d'identifiants de societes sa valeur normale après la suite 022 (sinon le test 017 échoue ensuite).
    ['tests/Feature/ModulesSocietes022FeatureTest.php', 'CompteurSocietes024::restaurer',
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        parent::tearDown();",
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        \\Tests\\Concerns\\CompteurSocietes024::restaurer();\n        parent::tearDown();", true],
    // Optionnel (livraison 023 présente) : rend au compteur d'identifiants de societes sa valeur normale après les tests.
    ['tests/Feature/RefacturationInterne023FeatureTest.php', 'CompteurSocietes024::restaurer',
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        parent::tearDown();",
        "        while (DB::transactionLevel() > 0) {\n            DB::rollBack();\n        }\n        \\Tests\\Concerns\\CompteurSocietes024::restaurer();\n        parent::tearDown();", true],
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
$dir = $racine.'/.fortitude_backups/edits024_'.date('Ymd_His');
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

### FILE: apply_nav_024.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute le lien « Mandats de service » dans le menu Holding. Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'mandats024.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
// Ancre : fin du bloc « Refacturation interne » (023) si présent, sinon le lien Gouvernance groupe (017).
$ancreFin = str_contains($contenu, "route('refact023.index')") ? 'refact023' : 'groupe017';
$sortie = []; $insere = false; $dansBloc = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? ''; $sepIns = $sep !== '' ? $sep : "\n";
    if (str_contains($ligne, "routeIs('holding.*'")) {
        if (str_contains($ligne, "'refact023.*')")) { $ligne = str_replace("'refact023.*')", "'refact023.*', 'mandats024.*')", $ligne); }
        elseif (str_contains($ligne, "'direction021l.groupe')")) { $ligne = str_replace("'direction021l.groupe')", "'direction021l.groupe', 'mandats024.*')", $ligne); }
    }
    $sortie[] = $ligne.$sep;
    if ($insere) { continue; }
    if ($ancreFin === 'refact023') {
        if (str_contains($ligne, "route('refact023.index')")) { $dansBloc = true; }
        if ($dansBloc && trim($ligne) === '@endif') { $apres = true; } else { $apres = false; }
    } else {
        $apres = str_contains($ligne, "route('groupe017.index')");
    }
    if ($apres) {
        $sortie[] = "            @if(\\App\\Support\\AccesMandats024::consulter(auth()->user()))".$sep;
        $sortie[] = "                <a href=\"{{ route('mandats024.index') }}\" @if(request()->routeIs('mandats024.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Mandats de service</span></a>".$sepIns;
        $sortie[] = "            @endif".$sepIns;
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav024_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Concerns/CompteurSocietes024.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Les tests qui créent des sociétés à identifiant fixe (201–254) font avancer le compteur AUTO_INCREMENT
 * de societes (TINYINT) jusqu'à 255 ; un test qui laisse la base choisir l'identifiant échoue ensuite.
 * À appeler APRÈS le rollback (un ALTER TABLE valide implicitement toute transaction ouverte).
 */
final class CompteurSocietes024
{
    public static function restaurer(): void
    {
        if (DB::transactionLevel() > 0) {
            return;
        }
        $suivant = (int) DB::table('societes')->max('id') + 1;
        DB::statement('ALTER TABLE societes AUTO_INCREMENT = '.$suivant);
    }
}
```

### FILE: tests/Unit/MandatsService024UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CatalogueServices024;
use App\Support\ModulesSocietes022;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class MandatsService024UnitTest extends TestCase
{
    public function test_catalogue_ne_donne_jamais_de_role_local_sensible(): void
    {
        foreach (CatalogueServices024::SERVICES as $code => $service) {
            self::assertNotEmpty($service['roles'], $code);
            foreach ($service['roles'] as $role) {
                self::assertContains($role, ModulesSocietes022::ROLES, "$code : rôle inconnu $role");
                self::assertNotContains($role, ['direction', 'lecteur', 'stock'], "$code : rôle interdit en mandat");
            }
        }
    }

    public function test_catalogue_ne_reference_que_des_modules_existants_et_des_niveaux_valides(): void
    {
        foreach (CatalogueServices024::SERVICES as $code => $service) {
            self::assertNotEmpty($service['modules'], $code);
            foreach ($service['modules'] as $module => $niveau) {
                self::assertArrayHasKey($module, ModulesSocietes022::MODULES, "$code : module inconnu $module");
                self::assertContains($niveau, [CatalogueServices024::LECTURE, CatalogueServices024::ECRITURE], "$code/$module");
            }
        }
    }

    public function test_seul_le_service_comptable_ecrit_dans_la_finance(): void
    {
        $finance = ['facturation', 'fournisseurs', 'tresorerie', 'resultats', 'recouvrement', 'importations'];
        foreach (CatalogueServices024::SERVICES as $code => $service) {
            foreach ($finance as $module) {
                if ($code !== 'comptabilite') {
                    self::assertArrayNotHasKey($module, $service['modules'], "$code ne doit pas toucher $module");
                }
            }
            self::assertArrayNotHasKey('stock', $service['modules'], $code);
        }
    }

    public function test_roles_de_service_seuls_pointent_vers_un_service_qui_les_donne(): void
    {
        foreach (CatalogueServices024::ROLES_SERVICE_SEULS as $role => $service) {
            self::assertContains($role, CatalogueServices024::rolesDeService($service));
        }
        self::assertSame([], CatalogueServices024::rolesDeService('inconnu'));
        self::assertSame([], CatalogueServices024::modules('inconnu'));
    }

    public function test_vue_blade_compile_et_sans_sortie_non_echappee(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/mandats024/index.blade.php');
        self::assertNotSame([], token_get_all(Blade::compileString($source), TOKEN_PARSE));
        self::assertStringNotContainsString('{!!', $source);
    }

    public function test_scripts_de_livraison_sont_idempotents_et_sauvegardent(): void
    {
        $racine = dirname(__DIR__, 2);
        $nav = (string) file_get_contents($racine.'/apply_nav_024.php');
        self::assertStringContainsString("str_contains(\$contenu, 'mandats024.index')", $nav);
        self::assertStringContainsString('.fortitude_backups', $nav);
        $edits = (string) file_get_contents($racine.'/apply_edits_024.php');
        self::assertStringContainsString('Déjà appliqué', $edits);
        self::assertStringContainsString('aucun fichier modifié', $edits);
        self::assertStringContainsString('.fortitude_backups', $edits);
    }
}
```

### FILE: tests/Feature/MandatsService024FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\MandatsService024Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Models\User;
use App\Services\GouvernanceGroupe017;
use App\Services\MandatsService024;
use App\Support\AccesCommercial;
use App\Support\AccesMfa;
use App\Support\AccesOperations;
use App\Support\AccesResiliation021J;
use App\Support\AccesTravail018;
use App\Support\ModulesSocietes022;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class MandatsService024FeatureTest extends TestCase
{
    private int $p;   // société prestataire
    private int $c;   // société cliente
    private int $x;   // société tierce
    private User $admin;
    private User $lecteurGroupe;
    private User $sansGroupe;
    private MandatsService024 $service;

    protected function setUp(): void
    {
        parent::setUp();
        $config = DB::connection()->getConfig();
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS utilisateur');
        if (config('app.env') !== 'testing' || ($config['driver'] ?? '') !== 'mysql'
            || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user'
            || (int) ($config['port'] ?? 0) !== 3307
            || $reel->nom !== 'fortitude_test'
            || ! str_starts_with((string) $reel->utilisateur, 'fortitude_test_user@')) {
            throw new \LogicException('ARRÊT : la suite 024 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'mandats_service_024',
            'restrictions_roles_modules_022', 'modules_societes_022'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 3; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T024'.$i, 'nom' => 'Société de test 024 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 3) {
            throw new \LogicException('Trois identifiants temporaires sont nécessaires pour 024.');
        }
        [$this->p, $this->c, $this->x] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteurGroupe = $this->utilisateur('lecture');
        $this->sansGroupe = $this->utilisateur('aucun');
        $this->service = app(MandatsService024::class);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        CompteurSocietes024::restaurer();
        parent::tearDown();
    }

    private function utilisateur(string $groupe = 'aucun', ?int $appartenance = null): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 024', 'email' => 'test024'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest024!', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1, 'societe_appartenance_id' => $appartenance,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function collaborateur(string $role, ?int $societe = null, ?int $appartenance = null): User
    {
        $societe ??= $this->p;
        $u = $this->utilisateur('aucun', $appartenance ?? $societe);
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $societe, 'role' => $role]);
        return $u;
    }

    private function role(User $u, int $societe): array
    {
        return DB::table('user_societes')->where('user_id', $u->id)->where('societe_id', $societe)
            ->orderBy('role')->pluck('role')->all();
    }

    private function derive(User $u, int $societe): array
    {
        return DB::table('user_societes')->where('user_id', $u->id)->where('societe_id', $societe)
            ->whereNotNull('mandat_id')->orderBy('role')->pluck('role')->all();
    }

    private function peut(User $u, int $societe, string $module, bool $ecriture = false): bool
    {
        return ModulesSocietes022::autoriseDansSociete($u, $societe, $module, $ecriture);
    }

    private function mandat(string $service, ?int $de = null, ?int $vers = null): int
    {
        return $this->service->creer($this->admin, $de ?? $this->p, $vers ?? $this->c, $service);
    }

    public function test_mandat_donne_les_roles_du_service_aux_seuls_collaborateurs_de_la_prestataire(): void
    {
        $compta = $this->collaborateur('comptable');
        $recouvr = $this->collaborateur('recouvrement');
        $direction = $this->collaborateur('direction');
        $commercial = $this->collaborateur('commercial');
        $sansAppartenance = $this->utilisateur();
        DB::table('user_societes')->insert(['user_id' => $sansAppartenance->id, 'societe_id' => $this->p, 'role' => 'comptable']);
        $autreSociete = $this->collaborateur('comptable', $this->x);

        $mandat = $this->mandat('comptabilite');

        self::assertSame(['comptable'], $this->derive($compta, $this->c));
        self::assertSame(['recouvrement'], $this->derive($recouvr, $this->c));
        self::assertSame([], $this->role($direction, $this->c), 'la direction n’est jamais dérivée');
        self::assertSame([], $this->role($commercial, $this->c), 'rôle hors service');
        self::assertSame([], $this->role($sansAppartenance, $this->c), 'sans société d’appartenance');
        self::assertSame([], $this->role($autreSociete, $this->c), 'collaborateur d’une autre société');
        self::assertSame($mandat, (int) DB::table('user_societes')->where('user_id', $compta->id)
            ->where('societe_id', $this->c)->value('mandat_id'));
        $audit = DB::table('audit_log')->where('societe_id', $this->c)->where('table_name', 'user_societes')
            ->where('row_id', $compta->id)->where('action', 'create')->value('apres');
        self::assertStringContainsString('"origine":"mandat"', (string) $audit);
    }

    public function test_aucune_propagation_en_chaine(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite', $this->p, $this->c);
        $this->mandat('comptabilite', $this->c, $this->x);
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
        self::assertSame([], $this->role($compta, $this->x), 'un accès dérivé ne se re-propage pas');
        $localC = $this->collaborateur('comptable', $this->c);
        $this->service->synchroniser($this->admin); // insertion directe en base : la commande de synchro rattrape
        self::assertSame(['comptable'], $this->derive($localC, $this->x), 'un vrai collaborateur de C est bien dérivé vers X');
    }

    public function test_revocation_immediate_et_reactivation(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        self::assertTrue($this->peut($compta, $this->c, 'facturation', true));
        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        self::assertSame([], $this->role($compta, $this->c));
        self::assertFalse($this->peut($compta, $this->c, 'facturation', true));
        // Audit du mandat : 2 lignes à la création (prestataire + cliente) et 2 à la révocation.
        self::assertSame(4, DB::table('audit_log')->where('table_name', 'mandats_service_024')->where('row_id', $id)->count());
        self::assertSame($id, $this->mandat('comptabilite'), 'la réactivation réutilise le mandat');
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
    }

    public function test_profil_comptabilite_limite_aux_modules_du_service(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        foreach (['facturation', 'fournisseurs', 'tresorerie', 'resultats', 'recouvrement', 'importations'] as $m) {
            self::assertTrue($this->peut($compta, $this->c, $m, true), "$m écriture");
        }
        foreach (['clients', 'contrats', 'catalogue'] as $m) {
            self::assertTrue($this->peut($compta, $this->c, $m), "$m lecture");
            self::assertFalse($this->peut($compta, $this->c, $m, true), "$m écriture interdite");
        }
        foreach (['commercial', 'stock', 'operations', 'resiliations', 'travail'] as $m) {
            self::assertFalse($this->peut($compta, $this->c, $m), "$m interdit");
        }
        // Non-régression : un comptable LOCAL de C garde le comportement historique (héritage).
        $local = $this->collaborateur('comptable', $this->c);
        self::assertTrue($this->peut($local, $this->c, 'commercial'));
        self::assertTrue($this->peut($this->admin, $this->c, 'stock', true));
    }

    public function test_profils_commercial_juridique_et_intervention(): void
    {
        $commercial = $this->collaborateur('commercial');
        $juriste = $this->collaborateur('juridique');
        $intervenant = $this->collaborateur('intervenant');
        $this->mandat('commercial');
        $this->mandat('juridique');
        $this->mandat('intervention');

        self::assertTrue($this->peut($commercial, $this->c, 'commercial', true));
        self::assertFalse($this->peut($commercial, $this->c, 'clients', true));
        self::assertFalse($this->peut($commercial, $this->c, 'facturation'));
        self::assertFalse($this->peut($commercial, $this->c, 'stock'));

        self::assertTrue($this->peut($juriste, $this->c, 'resiliations'));
        self::assertFalse($this->peut($juriste, $this->c, 'resiliations', true));
        self::assertTrue($this->peut($juriste, $this->c, 'contrats'));
        self::assertTrue($this->peut($juriste, $this->c, 'travail', true));
        foreach (['facturation', 'operations', 'commercial', 'stock', 'tresorerie'] as $m) {
            self::assertFalse($this->peut($juriste, $this->c, $m), "juriste : $m");
        }

        self::assertTrue($this->peut($intervenant, $this->c, 'operations', true));
        self::assertTrue($this->peut($intervenant, $this->c, 'travail', true));
        foreach (['facturation', 'commercial', 'resiliations', 'stock', 'recouvrement'] as $m) {
            self::assertFalse($this->peut($intervenant, $this->c, $m), "intervenant : $m");
        }
    }

    public function test_roles_de_service_seuls_sont_limites_meme_dans_leur_societe_dorigine(): void
    {
        $juriste = $this->collaborateur('juridique');
        $intervenant = $this->collaborateur('intervenant');
        self::assertTrue($this->peut($juriste, $this->p, 'contrats'));
        self::assertFalse($this->peut($juriste, $this->p, 'contrats', true));
        self::assertFalse($this->peut($juriste, $this->p, 'facturation'));
        self::assertTrue($this->peut($intervenant, $this->p, 'operations', true));
        self::assertFalse($this->peut($intervenant, $this->p, 'facturation'));
        self::assertFalse($this->peut($intervenant, $this->p, 'commercial'));
    }

    public function test_les_restrictions_022_par_role_restent_applicables_aux_acces_de_mandat(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        DB::table('restrictions_roles_modules_022')->insert([
            'societe_id' => $this->c, 'role' => 'comptable', 'module' => 'tresorerie',
            'restriction' => 'bloque', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('restrictions_roles_modules_022')->insert([
            'societe_id' => $this->c, 'role' => 'comptable', 'module' => 'resultats',
            'restriction' => 'lecture', 'created_at' => now(), 'updated_at' => now(),
        ]);
        self::assertFalse($this->peut($compta, $this->c, 'tresorerie'));
        self::assertTrue($this->peut($compta, $this->c, 'resultats'));
        self::assertFalse($this->peut($compta, $this->c, 'resultats', true));
        DB::table('modules_societes_022')->insert(['societe_id' => $this->c, 'module' => 'facturation',
            'actif' => 0, 'created_at' => now(), 'updated_at' => now()]);
        self::assertFalse($this->peut($compta, $this->c, 'facturation'), 'module désactivé chez la cliente');
    }

    public function test_controles_de_politique_et_mfa_pour_les_nouveaux_acces(): void
    {
        $intervenant = $this->collaborateur('intervenant');
        $juriste = $this->collaborateur('juridique');
        $recouvr = $this->collaborateur('recouvrement');
        $this->mandat('intervention');
        $this->mandat('juridique');
        $this->mandat('comptabilite');

        session()->put('societe_active_id', $this->c);
        self::assertTrue(AccesOperations::ecrire($intervenant));
        self::assertTrue(AccesTravail018::ecrire($intervenant));
        self::assertFalse(AccesCommercial::ecrire($intervenant));
        self::assertTrue(AccesResiliation021J::voir($juriste));
        self::assertFalse(AccesResiliation021J::demander($juriste));
        self::assertFalse(AccesResiliation021J::voir($intervenant));
        self::assertTrue(AccesTravail018::ecrire($juriste));
        self::assertFalse(AccesOperations::ecrire($juriste));

        // MFA : tout accès issu d'un mandat l'exige ; un recouvrement purement local ne l'exige pas (historique).
        self::assertTrue(AccesMfa::requis($recouvr));
        self::assertTrue(AccesMfa::requis($intervenant));
        $localSeul = $this->collaborateur('recouvrement', $this->x);
        self::assertFalse(AccesMfa::requis($localSeul));
    }

    public function test_attribution_locale_remplace_lacces_derive_et_retrait_dun_derive_est_refuse(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        $gouv = app(GouvernanceGroupe017::class);
        try {
            $gouv->retirerRoleLocal($this->admin, $this->c, $compta->id, 'comptable');
            self::fail('Retrait d’un accès dérivé : refus attendu');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('role', $e->errors());
        }
        self::assertSame(['comptable'], $this->derive($compta, $this->c));

        $gouv->attribuerRoleLocal($this->admin, $this->c, $compta->id, 'comptable');
        self::assertSame([], $this->derive($compta, $this->c), 'devenu local');
        self::assertSame(['comptable'], $this->role($compta, $this->c));
        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        self::assertSame(['comptable'], $this->role($compta, $this->c), 'le rôle local survit à la révocation');

        $this->expectException(ValidationException::class);
        $gouv->attribuerRoleLocal($this->admin, $this->c, $compta->id, 'comptable');
    }

    public function test_retrait_du_role_dorigine_retire_lacces_derive(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
        app(GouvernanceGroupe017::class)->retirerRoleLocal($this->admin, $this->p, $compta->id, 'comptable');
        self::assertSame([], $this->role($compta, $this->c));
        app(GouvernanceGroupe017::class)->attribuerRoleLocal($this->admin, $this->p, $compta->id, 'comptable');
        self::assertSame(['comptable'], $this->derive($compta, $this->c), 'le rôle d’origine rétabli rouvre l’accès');
    }

    public function test_validation_et_droits_de_gestion_des_mandats(): void
    {
        $cas = [
            'même société' => [$this->p, $this->p, 'comptabilite', 'societe_cliente_id'],
            'service inconnu' => [$this->p, $this->c, 'inconnu', 'service'],
        ];
        foreach ($cas as $nom => [$de, $vers, $service, $champ]) {
            try {
                $this->service->creer($this->admin, $de, $vers, $service);
                self::fail('Refus attendu : '.$nom);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($champ, $e->errors(), $nom);
            }
        }
        DB::table('societes')->where('id', $this->x)->update(['actif' => 0]);
        try {
            $this->service->creer($this->admin, $this->p, $this->x, 'comptabilite');
            self::fail('société inactive');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('societe_prestataire_id', $e->errors());
        }
        $id = $this->mandat('comptabilite');
        try {
            $this->mandat('comptabilite');
            self::fail('doublon actif');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('service', $e->errors());
        }
        foreach ([$this->lecteurGroupe, $this->sansGroupe] as $acteur) {
            foreach ([
                fn () => $this->service->creer($acteur, $this->p, $this->x, 'juridique'),
                fn () => $this->service->revoquer($acteur, $id, 'Motif suffisant'),
                fn () => $this->service->definirAppartenance($acteur, $this->admin->id, $this->p),
            ] as $action) {
                try {
                    $action();
                    self::fail('403 attendu');
                } catch (HttpException $e) {
                    self::assertSame(403, $e->getStatusCode());
                }
            }
        }
        try {
            $this->service->revoquer($this->admin, $id, 'abc');
            self::fail('motif trop court');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('motif', $e->errors());
        }
        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        try {
            $this->service->revoquer($this->admin, $id, 'Deuxième tentative');
            self::fail('404 attendu');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public function test_changement_de_societe_dappartenance_ouvre_et_ferme_les_acces(): void
    {
        $u = $this->utilisateur();
        DB::table('user_societes')->insert(['user_id' => $u->id, 'societe_id' => $this->p, 'role' => 'comptable']);
        $this->mandat('comptabilite');
        self::assertSame([], $this->role($u, $this->c));
        $this->service->definirAppartenance($this->admin, $u->id, $this->p);
        self::assertSame(['comptable'], $this->derive($u, $this->c));
        $this->service->definirAppartenance($this->admin, $u->id, $this->x);
        self::assertSame([], $this->role($u, $this->c));
        $this->service->definirAppartenance($this->admin, $u->id, $this->p);
        $this->service->definirAppartenance($this->admin, $u->id, null);
        self::assertSame([], $this->role($u, $this->c));
        self::assertGreaterThanOrEqual(4, DB::table('audit_log')->where('table_name', 'users')->where('row_id', $u->id)->count());
        $this->expectException(ValidationException::class);
        $this->service->definirAppartenance($this->admin, $u->id, 999);
    }

    public function test_synchronisation_idempotente_detection_des_ecarts_et_garde_immediate(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        self::assertSame(0, $this->service->ecarts());
        self::assertSame(['ajoutes' => 0, 'retires' => 0], $this->service->synchroniser($this->admin));

        // Dérive 1 : ligne dérivée supprimée « à la main ».
        DB::table('user_societes')->where('user_id', $compta->id)->where('societe_id', $this->c)->delete();
        self::assertSame(1, $this->service->ecarts());
        self::assertSame(['ajoutes' => 1, 'retires' => 0], $this->service->synchroniser($this->admin));

        // Dérive 2 : ligne dérivée illégitime (collaborateur non éligible) rattachée à un mandat actif.
        $intrus = $this->utilisateur('aucun', $this->x);
        DB::table('user_societes')->insert(['user_id' => $intrus->id, 'societe_id' => $this->c, 'role' => 'comptable', 'mandat_id' => $id]);
        self::assertSame(1, $this->service->ecarts());
        self::assertSame(['ajoutes' => 0, 'retires' => 1], $this->service->synchroniser($this->admin));
        self::assertSame([], $this->role($intrus, $this->c));

        // Garde immédiate : mandat désactivé directement en base, SANS resynchronisation.
        DB::table('mandats_service_024')->where('id', $id)->update(['actif' => 0]);
        self::assertFalse($this->peut($compta, $this->c, 'facturation', true), 'refus immédiat sans attendre la synchro');
        self::assertSame(1, $this->service->ecarts());
    }

    public function test_societe_cliente_inactive_retire_les_acces(): void
    {
        $compta = $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        DB::table('societes')->where('id', $this->c)->update(['actif' => 0]);
        $this->service->synchroniser($this->admin);
        self::assertSame([], $this->role($compta, $this->c));
        DB::table('societes')->where('id', $this->c)->update(['actif' => 1]);
        $this->service->synchroniser($this->admin);
        self::assertSame(['comptable'], $this->derive($compta, $this->c));
    }

    public function test_commande_de_synchronisation(): void
    {
        $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        $this->artisan('fortitude:synchroniser-mandats', ['--simuler' => true])->assertExitCode(0);
        $this->artisan('fortitude:synchroniser-mandats')->assertExitCode(0);
    }

    public function test_requetes_http_de_bout_en_bout_avec_un_acces_derive(): void
    {
        $compta = $this->collaborateur('comptable');
        $id = $this->mandat('comptabilite');
        $session = ['societe_active_id' => $this->c, 'fortitude_mfa_user_id' => $compta->id];

        // Sans validation MFA : un accès issu d'un mandat exige la double authentification.
        $this->actingAs($compta)->withSession(['societe_active_id' => $this->c])
            ->get('/factures')->assertRedirect();

        foreach (['/factures', '/tresorerie', '/clients'] as $url) {
            $this->actingAs($compta)->withSession($session)->get($url)->assertOk();
        }
        foreach (['/stock', '/commercial', '/operations'] as $url) {
            $this->actingAs($compta)->withSession($session)->get($url)->assertForbidden();
        }
        // Les pages de groupe restent fermées à un collaborateur de service.
        foreach (['/groupe/mandats', '/groupe/refacturations', '/groupe/gouvernance'] as $url) {
            $this->actingAs($compta)->withSession($session)->get($url)->assertForbidden();
        }

        $this->service->revoquer($this->admin, $id, 'Fin de la prestation');
        $this->actingAs($compta)->withSession($session)->get('/factures')->assertForbidden();
    }

    public function test_routes_protegees_par_la_chaine_de_securite(): void
    {
        $attendues = ['mandats024.index' => 'GET', 'mandats024.store' => 'POST', 'mandats024.synchroniser' => 'POST',
            'mandats024.appartenance' => 'PATCH', 'mandats024.revoquer' => 'PATCH'];
        foreach ($attendues as $nom => $methode) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            self::assertContains($methode, $route->methods(), $nom);
            $middlewares = $route->gatherMiddleware();
            self::assertContains('auth', $middlewares, $nom);
            self::assertContains(VerifierMfaFortitude::class, $middlewares, $nom);
            self::assertContains(LectureGroupeSeulement::class, $middlewares, $nom);
        }
    }

    public function test_page_se_rend_et_echappe_le_contenu(): void
    {
        DB::table('societes')->where('id', $this->p)->update(['nom' => '<script>alert(1)</script>']);
        $this->collaborateur('comptable');
        $this->mandat('comptabilite');
        $this->actingAs($this->admin);
        session()->put('societe_active_id', $this->c);
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $requete = Request::create('/groupe/mandats');
        $requete->setUserResolver(fn () => $this->admin);
        $html = app(MandatsService024Controller::class)->index($requete, $this->service)->render();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('Mandats de service entre sociétés', $html);
        self::assertStringContainsString('Accès dérivés effectifs', $html);
    }
}
```

### FILE: phpunit.fortitude024.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 024 — Mandats de service">
        <file>tests/Unit/MandatsService024UnitTest.php</file>
        <file>tests/Feature/MandatsService024FeatureTest.php</file>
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

### FILE: GUIDE_024_MANDATS_DE_SERVICE.md | MODE: create
````markdown
# Livraison 024 — Mandats de service entre sociétés du groupe

Prérequis : livraison 022 installée (livraison 023 recommandée).

## Principe
Un mandat dit : la société prestataire P rend le service S à la société cliente C. Les collaborateurs de P
(société d'appartenance renseignée) reçoivent chez C le même rôle que leur rôle direct chez P, pour les rôles du
service, et seulement sur les modules du service. Ces accès sont des lignes dérivées de `user_societes`
(colonne `mandat_id`), recalculées en entier par un service unique.

| Service | Rôles donnés | Modules (L = lecture, E = écriture) |
|---|---|---|
| Comptabilité, facturation, recouvrement | comptable, recouvrement | factures, fournisseurs, trésorerie, résultats, recouvrement, imports (E) ; clients, contrats, catalogue (L) |
| Développement commercial | commercial | commercial (E) ; clients, contrats, catalogue (L) |
| Juridique et administratif | juridique | tâches (E) ; clients, contrats, résiliations (L) |
| Intervention et supervision | intervenant | SAV et réclamations, tâches (E) ; clients, contrats (L) |

Règles de sécurité :
- Jamais « direction », « lecteur » ni « stock » par mandat. Les responsables doivent recevoir explicitement le rôle de fonction.
- Aucune propagation en chaîne : seuls les rôles DIRECTS de la société d'appartenance sont dérivés.
- Révocation immédiate : le commutateur de modules ignore tout accès dont le mandat n'est plus actif, même avant la synchronisation.
- Tout accès issu d'un mandat exige la double authentification (MFA).
- Les rôles `juridique` et `intervenant` sont limités à leur profil de modules partout, y compris dans leur société d'origine.
- Les restrictions par rôle et les modules désactivés (022) restent applicables.

## Installation
```cmd
php apply_patch.php livraison_024_mandats_de_service.md
php artisan migrate
php apply_edits_024.php
php apply_nav_024.php
php artisan optimize:clear
```
Ordre important : `apply_edits_024.php` après `migrate` (le contrôle MFA lit la nouvelle colonne).
Retour arrière : restaurer les fichiers depuis `.fortitude_backups` puis `php artisan migrate:rollback --step=1`
(supprime les accès dérivés et les rôles juridique/intervenant).

## Mise en service
1. Page Holding et gouvernance > Mandats de service (direction groupe `complet`).
2. Renseigner la société d'appartenance de chaque collaborateur de service.
3. Créer les mandats (ex. Aurion → Aegis, service comptabilité) et contrôler « Accès dérivés effectifs ».
4. Après tout import ou création de rôles hors de l'application : `php artisan fortitude:synchroniser-mandats`
   (`--simuler` affiche les écarts sans rien modifier).

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude024.xml
vendor\bin\phpunit -c phpunit.fortitude022.xml
```

## Recette manuelle
1. Compte `complet` : créer le mandat Aurion → Aegis (comptabilité) ; un comptable d'Aurion apparaît en accès dérivé chez Aegis.
2. Ce comptable (avec MFA) change de société active : factures, trésorerie et recouvrement s'ouvrent ; commercial, stock et SAV répondent 403.
3. Révoquer le mandat avec un motif : l'accès disparaît à la requête suivante.
4. Tenter de retirer l'accès dérivé depuis Gouvernance groupe : refus avec message « révoquez le mandat ».
5. Compte `lecture` : la page s'affiche sans formulaire ni boutons d'action.

## Limites connues
- La société d'appartenance se règle à la main (aucun écran de création d'utilisateur n'existe).
- Le tableau de bord affiche à tout membre d'une société le nombre de clients (les chiffres financiers restent réservés).
- Les rôles juridique et intervenant ne couvrent que les modules existants ; le RH n'a pas encore de module.
- Le test 017 laisse la base choisir l’identifiant des sociétés : il échouait après la suite 022, qui épuisait le compteur TINYINT de `societes`. Les tests 022, 023 et 024 le rétablissent désormais après exécution.
````
