# Livraison 032 — Fondations du groupe : sociétés, utilisateurs, mot de passe et garde-fou des tests

Installation : voir GUIDE_032_FONDATIONS_GROUPE_UTILISATEURS.md.
1. `php apply_patch.php livraison_032_fondations_groupe_utilisateurs.md`
2. `php apply_nav_032.php`
3. `php artisan migrate`
4. `php artisan fortitude:groupe-installer`

### FILE: database/migrations/2026_11_20_032000_utilisateurs_securite_032.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Comptes utilisateurs du groupe : indicateur « changement de mot de passe obligatoire » (mot de passe temporaire
 * remis par la direction groupe) et date du dernier changement. Aucune donnée existante n'est modifiée.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', static function (Blueprint $t): void {
            $t->boolean('doit_changer_mot_de_passe')->default(false);
            $t->dateTime('mot_de_passe_change_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', static function (Blueprint $t): void {
            $t->dropColumn(['doit_changer_mot_de_passe', 'mot_de_passe_change_le']);
        });
    }
};
```

### FILE: app/Support/CatalogueGroupe032.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Sociétés opérationnelles du groupe Fortitude Partners (Madagascar). La holding (Fortitude Partners Ltd, Île Maurice)
 * n'est PAS une société de cette liste : elle est représentée par les comptes à accès groupe (« lecture » / « complet »),
 * afin de ne pas fausser les consolidations (devise, périmètre).
 * Les codes contiennent le nom court de la marque : ThemeSociete019B s'en sert pour appliquer la palette de chaque société.
 */
final class CatalogueGroupe032
{
    /** @var array<string, array{nom:string, couleur:string, activite:string}> */
    public const SOCIETES = [
        'NEXORA' => ['nom' => 'Nexora Solutions', 'couleur' => '#8740C5', 'activite' => 'Développement commercial et coordination'],
        'ARGOS' => ['nom' => 'Argos Vision 24', 'couleur' => '#057EB3', 'activite' => 'Vidéotélésurveillance 24/7'],
        'AEGIS24' => ['nom' => 'Aegis Alarm 24', 'couleur' => '#BF2C45', 'activite' => 'Télésurveillance et alarmes 24/7'],
        'SENTINEL' => ['nom' => 'Sentinel Response', 'couleur' => '#9F7629', 'activite' => 'Intervention et sécurité terrain, gardiennage'],
        'ASTERIA' => ['nom' => 'Asteria Services', 'couleur' => '#376F9C', 'activite' => 'RH, juridique et administratif'],
        'AURION' => ['nom' => 'Aurion', 'couleur' => '#267C4C', 'activite' => 'Finance, facturation et recouvrement'],
    ];

    public const ROLES = ['direction', 'comptable', 'recouvrement', 'commercial', 'stock', 'lecteur', 'juridique', 'intervenant'];

    public const ACCES_GROUPE = ['aucun', 'lecture', 'complet'];
}
```

### FILE: app/Services/InstallationGroupe032.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\DB;

/** Crée les sociétés opérationnelles du groupe qui manquent. Idempotent : une société existante n'est jamais modifiée. */
final class InstallationGroupe032
{
    /** @return array{crees: list<string>, existantes: list<string>} */
    public function installer(bool $actives = true): array
    {
        return DB::transaction(function () use ($actives): array {
            $crees = [];
            $existantes = [];
            foreach (CatalogueGroupe032::SOCIETES as $code => $fiche) {
                if (DB::table('societes')->where('code', $code)->exists()) {
                    $existantes[] = $code;
                    continue;
                }
                $id = (int) DB::table('societes')->insertGetId([
                    'code' => $code,
                    'nom' => $fiche['nom'],
                    'couleur' => $fiche['couleur'],
                    'devise' => 'MGA',
                    'tva_taux' => '0.2000',
                    'actif' => $actives ? 1 : 0,
                ]);
                DB::table('audit_log')->insert([
                    'societe_id' => $id, 'user_id' => null, 'table_name' => 'societes', 'row_id' => $id, 'action' => 'create',
                    'avant' => null,
                    'apres' => json_encode(['code' => $code, 'nom' => $fiche['nom'], 'actif' => $actives ? 1 : 0, 'origine' => 'installation groupe 032'], JSON_THROW_ON_ERROR),
                ]);
                $crees[] = $code;
            }

            return ['crees' => $crees, 'existantes' => $existantes];
        });
    }
}
```

### FILE: app/Services/UtilisateursGroupe032.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Comptes utilisateurs du groupe. Règles : jamais de mot de passe ni de condensat dans les journaux ; un mot de passe
 * temporaire force un changement à la première connexion ; l'accès groupe (lecture/complet) n'est attribué que par la
 * commande console, jamais depuis l'interface ; on ne peut ni se désactiver soi-même ni retirer le dernier accès groupe complet.
 */
final class UtilisateursGroupe032
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public function genererMotDePasse(int $longueur = 14): string
    {
        $mot = '';
        $max = strlen(self::ALPHABET) - 1;
        do {
            $mot = '';
            for ($i = 0; $i < $longueur; $i++) {
                $mot .= self::ALPHABET[random_int(0, $max)];
            }
        } while (! preg_match('/[a-z]/', $mot) || ! preg_match('/[A-Z]/', $mot) || ! preg_match('/\d/', $mot));

        return $mot;
    }

    public function validerMotDePasse(string $motDePasse, string $email = ''): void
    {
        $erreurs = [];
        if (mb_strlen($motDePasse) < 12) {
            $erreurs[] = 'Le mot de passe doit contenir au moins 12 caractères.';
        }
        if (! preg_match('/\p{L}/u', $motDePasse) || ! preg_match('/\d/', $motDePasse)) {
            $erreurs[] = 'Le mot de passe doit contenir au moins une lettre et un chiffre.';
        }
        $local = mb_strtolower((string) strstr($email, '@', true));
        if ($local !== '' && mb_strlen($local) >= 4 && str_contains(mb_strtolower($motDePasse), $local)) {
            $erreurs[] = 'Le mot de passe ne doit pas contenir l’identifiant de l’adresse e-mail.';
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages(['mot_de_passe' => $erreurs]);
        }
    }

    /**
     * @param array{nom:string,email:string,societe_appartenance_id?:int|null,acces_groupe?:string,mot_de_passe?:string|null,forcer_changement?:bool} $d
     * @return array{id:int, mot_de_passe:string}
     */
    public function creer(?User $acteur, array $d): array
    {
        $email = mb_strtolower(trim($d['email']));
        $acces = $d['acces_groupe'] ?? 'aucun';
        if (! in_array($acces, CatalogueGroupe032::ACCES_GROUPE, true)) {
            throw ValidationException::withMessages(['acces_groupe' => 'Accès groupe inconnu.']);
        }
        if (DB::table('users')->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'Cette adresse e-mail est déjà utilisée.']);
        }
        $motDePasse = $d['mot_de_passe'] ?? null;
        $genere = $motDePasse === null || $motDePasse === '';
        if ($genere) {
            $motDePasse = $this->genererMotDePasse();
        } else {
            $this->validerMotDePasse($motDePasse, $email);
        }
        $forcer = (bool) ($d['forcer_changement'] ?? $genere);
        $appartenance = $d['societe_appartenance_id'] ?? null;

        $id = DB::transaction(function () use ($acteur, $d, $email, $acces, $motDePasse, $forcer, $appartenance): int {
            $id = (int) DB::table('users')->insertGetId([
                'nom' => trim($d['nom']),
                'email' => $email,
                'password_hash' => Hash::make($motDePasse),
                'acces_groupe' => $acces,
                'actif' => 1,
                'societe_appartenance_id' => $appartenance,
                'doit_changer_mot_de_passe' => $forcer ? 1 : 0,
                'mot_de_passe_change_le' => $forcer ? null : now(),
            ]);
            $this->auditer($acteur, $appartenance, $id, 'create', null, [
                'nom' => trim($d['nom']), 'email' => $email, 'acces_groupe' => $acces, 'actif' => 1,
                'societe_appartenance_id' => $appartenance,
            ]);
            $this->evenement($acteur, 'utilisateur.cree', $id);

            return $id;
        });

        return ['id' => $id, 'mot_de_passe' => $motDePasse];
    }

    public function attribuerRole(?User $acteur, int $userId, int $societeId, string $role): void
    {
        if (! in_array($role, CatalogueGroupe032::ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'Rôle inconnu.']);
        }
        DB::transaction(function () use ($acteur, $userId, $societeId, $role): void {
            if (! DB::table('societes')->where('id', $societeId)->exists()) {
                throw ValidationException::withMessages(['societe_id' => 'Société introuvable.']);
            }
            if (DB::table('user_societes')->where('user_id', $userId)->where('societe_id', $societeId)->where('role', $role)->exists()) {
                return;
            }
            DB::table('user_societes')->insert(['user_id' => $userId, 'societe_id' => $societeId, 'role' => $role]);
            DB::table('audit_log')->insert([
                'societe_id' => $societeId, 'user_id' => $acteur?->id, 'table_name' => 'user_societes', 'row_id' => $userId,
                'action' => 'create', 'avant' => null,
                'apres' => json_encode(['user_id' => $userId, 'societe_id' => $societeId, 'role' => $role], JSON_THROW_ON_ERROR),
            ]);
            if (MandatsService024::installe()) {
                app(MandatsService024::class)->synchroniser($acteur);
            }
        });
    }

    public function changerEtat(User $acteur, int $cibleId, bool $actif): void
    {
        DB::transaction(function () use ($acteur, $cibleId, $actif): void {
            $cible = DB::table('users')->where('id', $cibleId)->lockForUpdate()->first();
            if ($cible === null) {
                abort(404);
            }
            if ((bool) $cible->actif === $actif) {
                return;
            }
            if (! $actif) {
                if ((int) $cible->id === (int) $acteur->id) {
                    throw ValidationException::withMessages(['etat' => 'Vous ne pouvez pas désactiver votre propre compte.']);
                }
                if ($cible->acces_groupe === 'complet'
                    && DB::table('users')->where('acces_groupe', 'complet')->where('actif', 1)->where('id', '<>', $cible->id)->doesntExist()) {
                    throw ValidationException::withMessages(['etat' => 'Dernier accès groupe complet actif : désactivation refusée.']);
                }
            }
            DB::table('users')->where('id', $cibleId)->update(['actif' => $actif ? 1 : 0]);
            $this->auditer($acteur, $cible->societe_appartenance_id, $cibleId, 'update', ['actif' => (int) $cible->actif], ['actif' => $actif ? 1 : 0]);
            $this->evenement($acteur, $actif ? 'utilisateur.active' : 'utilisateur.desactive', $cibleId);
        });
    }

    /** Nouveau mot de passe temporaire, à remettre de vive voix ou par un canal sûr ; changement obligatoire à la connexion suivante. */
    public function reinitialiser(User $acteur, int $cibleId): string
    {
        if ($cibleId === (int) $acteur->id) {
            throw ValidationException::withMessages(['etat' => 'Pour votre propre compte, utilisez « Mon mot de passe ».']);
        }
        $motDePasse = $this->genererMotDePasse();
        DB::transaction(function () use ($acteur, $cibleId, $motDePasse): void {
            $cible = DB::table('users')->where('id', $cibleId)->lockForUpdate()->first();
            if ($cible === null) {
                abort(404);
            }
            if (! (bool) $cible->actif) {
                throw ValidationException::withMessages(['etat' => 'Compte inactif : réactivez-le avant de réinitialiser le mot de passe.']);
            }
            DB::table('users')->where('id', $cibleId)->update([
                'password_hash' => Hash::make($motDePasse),
                'doit_changer_mot_de_passe' => 1,
                'mot_de_passe_change_le' => null,
            ]);
            $this->auditer($acteur, $cible->societe_appartenance_id, $cibleId, 'update',
                ['doit_changer_mot_de_passe' => (int) $cible->doit_changer_mot_de_passe], ['doit_changer_mot_de_passe' => 1, 'motif' => 'réinitialisation']);
            $this->evenement($acteur, 'utilisateur.mot_de_passe_reinitialise', $cibleId);
        });

        return $motDePasse;
    }

    public function changerMotDePasse(User $user, string $actuel, string $nouveau): void
    {
        $ligne = DB::table('users')->where('id', $user->id)->first();
        if ($ligne === null || ! Hash::check($actuel, (string) $ligne->password_hash)) {
            throw ValidationException::withMessages(['mot_de_passe_actuel' => 'Mot de passe actuel incorrect.']);
        }
        if (hash_equals($actuel, $nouveau)) {
            throw ValidationException::withMessages(['mot_de_passe' => 'Le nouveau mot de passe doit être différent de l’actuel.']);
        }
        $this->validerMotDePasse($nouveau, (string) $ligne->email);
        DB::transaction(function () use ($user, $nouveau): void {
            DB::table('users')->where('id', $user->id)->update([
                'password_hash' => Hash::make($nouveau),
                'doit_changer_mot_de_passe' => 0,
                'mot_de_passe_change_le' => now(),
            ]);
            $this->evenement($user, 'utilisateur.mot_de_passe_change', (int) $user->id);
        });
    }

    private function auditer(?User $acteur, mixed $societe, int $cibleId, string $action, ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe === null ? null : (int) $societe,
            'user_id' => $acteur?->id,
            'table_name' => 'users',
            'row_id' => $cibleId,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }

    private function evenement(?User $acteur, string $type, int $cibleId): void
    {
        DB::table('security_events')->insert([
            'user_id' => $acteur?->id, 'societe_id' => null, 'event_type' => $type, 'outcome' => 'ok',
            'ip_fingerprint' => null, 'metadata' => json_encode(['cible_id' => $cibleId], JSON_THROW_ON_ERROR),
            'happened_at' => now(),
        ]);
    }
}
```

### FILE: app/Http/Middleware/ExigerChangementMotDePasse032.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte dont le mot de passe est temporaire (création ou réinitialisation par la direction groupe) ne peut rien faire
 * d'autre que configurer sa double authentification, changer son mot de passe ou se déconnecter.
 */
final class ExigerChangementMotDePasse032
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! (bool) $user->getAttribute('doit_changer_mot_de_passe')) {
            return $next($request);
        }
        if ($request->routeIs('compte032.*', 'mfa.*', 'deconnexion', 'connexion')) {
            return $next($request);
        }
        if ($request->expectsJson()) {
            abort(403, 'Changement de mot de passe obligatoire.');
        }

        return redirect()->route('compte032.mot-de-passe');
    }
}
```

### FILE: app/Http/Controllers/UtilisateursGroupe032Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\UtilisateursGroupe032;
use App\Support\AccesGroupe017;
use App\Support\CatalogueGroupe032;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class UtilisateursGroupe032Controller extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);

        $utilisateurs = DB::table('users as u')
            ->leftJoin('societes as s', 's.id', '=', 'u.societe_appartenance_id')
            ->leftJoin('user_mfa_credentials as m', 'm.user_id', '=', 'u.id')
            ->orderBy('u.nom')->limit(500)
            ->get(['u.id', 'u.nom', 'u.email', 'u.acces_groupe', 'u.actif', 'u.doit_changer_mot_de_passe',
                's.code as appartenance', 'm.confirmed_at as mfa_confirme']);
        $roles = DB::table('user_societes as us')
            ->join('societes as s', 's.id', '=', 'us.societe_id')
            ->whereNull('us.mandat_id')
            ->orderBy('s.code')->orderBy('us.role')
            ->get(['us.user_id', 's.code', 'us.role'])
            ->groupBy('user_id');
        $societes = DB::table('societes')->orderBy('code')->get(['id', 'code', 'nom', 'actif']);

        $reponse = response()->view('groupe032.utilisateurs', [
            'utilisateurs' => $utilisateurs, 'roles' => $roles, 'societes' => $societes,
            'rolesDisponibles' => CatalogueGroupe032::ROLES,
        ]);

        return $request->session()->has('mot_de_passe_temporaire') ? $reponse->header('Cache-Control', 'no-store') : $reponse;
    }

    public function store(Request $request, UtilisateursGroupe032 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:150'],
            'societe_appartenance_id' => ['nullable', 'integer', Rule::exists('societes', 'id')],
            'societe_id' => ['nullable', 'integer', 'required_with:role', Rule::exists('societes', 'id')],
            'role' => ['nullable', 'required_with:societe_id', Rule::in(CatalogueGroupe032::ROLES)],
        ]);
        $acteur = $request->user();
        $cree = $service->creer($acteur, [
            'nom' => $data['nom'], 'email' => $data['email'],
            'societe_appartenance_id' => isset($data['societe_appartenance_id']) ? (int) $data['societe_appartenance_id'] : null,
            'acces_groupe' => 'aucun',
        ]);
        if (! empty($data['societe_id']) && ! empty($data['role'])) {
            $service->attribuerRole($acteur, $cree['id'], (int) $data['societe_id'], $data['role']);
        }

        return redirect()->route('groupe032.utilisateurs')
            ->with('succes', 'Compte créé. Remettez le mot de passe temporaire ci-dessous à la personne : il ne sera plus affiché.')
            ->with('mot_de_passe_temporaire', ['email' => mb_strtolower(trim($data['email'])), 'mot_de_passe' => $cree['mot_de_passe']])
            ->header('Cache-Control', 'no-store');
    }

    public function etat(Request $request, int $utilisateur, UtilisateursGroupe032 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $data = $request->validate(['actif' => ['required', 'boolean']]);
        $service->changerEtat($request->user(), $utilisateur, (bool) $data['actif']);

        return redirect()->route('groupe032.utilisateurs')
            ->with('succes', $data['actif'] ? 'Compte réactivé.' : 'Compte désactivé : plus aucune connexion possible.');
    }

    public function reinitialiser(Request $request, int $utilisateur, UtilisateursGroupe032 $service): RedirectResponse
    {
        abort_unless(AccesGroupe017::administrer($request->user()), 403);
        $motDePasse = $service->reinitialiser($request->user(), $utilisateur);
        $email = (string) DB::table('users')->where('id', $utilisateur)->value('email');

        return redirect()->route('groupe032.utilisateurs')
            ->with('succes', 'Mot de passe réinitialisé. Remettez le mot de passe temporaire ci-dessous : il ne sera plus affiché.')
            ->with('mot_de_passe_temporaire', ['email' => $email, 'mot_de_passe' => $motDePasse])
            ->header('Cache-Control', 'no-store');
    }
}
```

### FILE: app/Http/Controllers/MotDePasse032Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\UtilisateursGroupe032;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class MotDePasse032Controller extends Controller
{
    public function form(Request $request): View
    {
        return view('compte032.mot-de-passe', ['obligatoire' => (bool) $request->user()->getAttribute('doit_changer_mot_de_passe')]);
    }

    public function maj(Request $request, UtilisateursGroupe032 $service): RedirectResponse
    {
        $data = $request->validate([
            'mot_de_passe_actuel' => ['required', 'string'],
            'mot_de_passe' => ['required', 'string', 'max:200', 'confirmed'],
        ]);
        $service->changerMotDePasse($request->user(), $data['mot_de_passe_actuel'], $data['mot_de_passe']);
        $request->session()->regenerate();

        return redirect()->route('tableau-de-bord')->with('succes', 'Mot de passe modifié.');
    }
}
```

### FILE: app/Providers/Groupe032ServiceProvider.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ExigerChangementMotDePasse032;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Livraison 032 : routes des utilisateurs du groupe et obligation de changer un mot de passe temporaire. */
final class Groupe032ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::pushMiddlewareToGroup('web', ExigerChangementMotDePasse032::class);
        if (! $this->app->routesAreCached() && is_file(base_path('routes/groupe032.php'))) {
            Route::middleware('web')->group(base_path('routes/groupe032.php'));
        }
    }
}
```

### FILE: bootstrap/providers.php | MODE: replace
```php
<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
    \App\Providers\Exploitation028ServiceProvider::class,
    \App\Providers\Groupe032ServiceProvider::class,
];
```

### FILE: routes/groupe032.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\MotDePasse032Controller as MotDePasse;
use App\Http\Controllers\UtilisateursGroupe032Controller as Utilisateurs;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Groupe032ServiceProvider avec le groupe « web ».
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:30,1'])
    ->prefix('groupe/utilisateurs')->name('groupe032.')->group(function (): void {
        Route::get('/', [Utilisateurs::class, 'index'])->name('utilisateurs');
        Route::post('/', [Utilisateurs::class, 'store'])->name('utilisateurs.store');
        Route::post('/{utilisateur}/etat', [Utilisateurs::class, 'etat'])->whereNumber('utilisateur')->name('utilisateurs.etat');
        Route::post('/{utilisateur}/reinitialiser', [Utilisateurs::class, 'reinitialiser'])->whereNumber('utilisateur')->name('utilisateurs.reinitialiser');
    });

// Changement de son propre mot de passe : accessible aussi aux comptes « lecture groupe » (pas de LectureGroupeSeulement).
Route::middleware(['auth', VerifierMfaFortitude::class, 'throttle:10,1'])
    ->prefix('compte/mot-de-passe')->name('compte032.')->group(function (): void {
        Route::get('/', [MotDePasse::class, 'form'])->name('mot-de-passe');
        Route::put('/', [MotDePasse::class, 'maj'])->name('mot-de-passe.maj');
    });
```

### FILE: resources/views/groupe032/utilisateurs.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Utilisateurs du groupe')
@section('content')
<div class="page-heading">
  <div><h1>Utilisateurs du groupe</h1><p class="muted">Création des comptes, activation, réinitialisation de mot de passe. Les rôles par société se règlent dans « Gouvernance groupe ».</p></div>
  <a class="button-link" href="{{ route('groupe017.index') }}">Gouvernance groupe</a>
</div>
@if($errors->any())<div role="alert" class="flash-error">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
@if(session('mot_de_passe_temporaire'))
<section class="detail-panel" style="max-width:none" role="status">
  <h2>Mot de passe temporaire</h2>
  <p>Compte : <strong>{{ session('mot_de_passe_temporaire')['email'] }}</strong></p>
  <p>Mot de passe : <code style="font-size:1.2em;user-select:all">{{ session('mot_de_passe_temporaire')['mot_de_passe'] }}</code></p>
  <p class="muted">Ce mot de passe n'est affiché qu'une seule fois. La personne devra le changer dès sa première connexion. Transmettez-le de vive voix ou par un canal sûr, jamais par e-mail en clair avec l'adresse du compte.</p>
</section>
@endif
<div class="table-scroll">
<table>
<thead><tr><th>Nom</th><th>E-mail</th><th>Appartenance</th><th>Accès groupe</th><th>Rôles locaux directs</th><th>Double authentification</th><th>État</th><th>Actions</th></tr></thead>
<tbody>
@forelse($utilisateurs as $u)
<tr>
  <td>{{ $u->nom }}</td>
  <td>{{ $u->email }}</td>
  <td>{{ $u->appartenance ?? '—' }}</td>
  <td>{{ $u->acces_groupe }}</td>
  <td>@forelse(($roles[$u->id] ?? collect()) as $r){{ $r->code }} : {{ $r->role }}@if(! $loop->last) · @endif @empty — @endforelse</td>
  <td>{{ $u->mfa_confirme ? 'Configurée' : 'Non configurée' }}</td>
  <td>{{ $u->actif ? 'Actif' : 'Désactivé' }}@if($u->doit_changer_mot_de_passe) · mot de passe temporaire @endif</td>
  <td>
    @if((int) $u->id !== (int) auth()->id())
    <form method="post" action="{{ route('groupe032.utilisateurs.etat', $u->id) }}" style="display:inline">@csrf
      <input type="hidden" name="actif" value="{{ $u->actif ? 0 : 1 }}">
      <button type="submit">{{ $u->actif ? 'Désactiver' : 'Réactiver' }}</button>
    </form>
    @if($u->actif)
    <form method="post" action="{{ route('groupe032.utilisateurs.reinitialiser', $u->id) }}" style="display:inline" onsubmit="return confirm('Réinitialiser le mot de passe de {{ e($u->nom) }} ?')">@csrf
      <button type="submit">Réinitialiser le mot de passe</button>
    </form>
    @endif
    @else Vous @endif
  </td>
</tr>
@empty
<tr><td colspan="8">Aucun utilisateur.</td></tr>
@endforelse
</tbody>
</table>
</div>
<section class="detail-panel" style="max-width:none">
<h2>Créer un compte</h2>
<p class="muted">Le compte est créé sans accès groupe. Un mot de passe temporaire est généré ; la personne devra le changer à sa première connexion. Les rôles « direction » et « comptable » (et tout accès par mandat) exigent ensuite la double authentification.</p>
<form method="post" action="{{ route('groupe032.utilisateurs.store') }}" class="form-panel">
@csrf
<div class="field-grid">
  <div class="field"><label for="g032-nom">Nom complet</label><input id="g032-nom" name="nom" required maxlength="100" value="{{ old('nom') }}"></div>
  <div class="field"><label for="g032-email">Adresse e-mail (identifiant)</label><input id="g032-email" name="email" type="email" required maxlength="150" value="{{ old('email') }}"></div>
  <div class="field"><label for="g032-app">Société d'appartenance</label><select id="g032-app" name="societe_appartenance_id"><option value="">—</option>
    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((string) old('societe_appartenance_id') === (string) $s->id)>{{ $s->code }} — {{ $s->nom }}</option>@endforeach
  </select></div>
  <div class="field"><label for="g032-soc">Rôle local : société (facultatif)</label><select id="g032-soc" name="societe_id"><option value="">—</option>
    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((string) old('societe_id') === (string) $s->id)>{{ $s->code }} — {{ $s->nom }}{{ $s->actif ? '' : ' (inactive)' }}</option>@endforeach
  </select></div>
  <div class="field"><label for="g032-role">Rôle local : rôle</label><select id="g032-role" name="role"><option value="">—</option>
    @foreach($rolesDisponibles as $r)<option value="{{ $r }}" @selected(old('role') === $r)>{{ $r }}</option>@endforeach
  </select></div>
</div>
<button class="primary" type="submit">Créer le compte</button>
</form>
</section>
@endsection
```

### FILE: resources/views/compte032/mot-de-passe.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Mon mot de passe')
@section('content')
<div class="page-heading"><div><h1>Mon mot de passe</h1>
@if($obligatoire)<p class="muted"><strong>Votre mot de passe est temporaire :</strong> vous devez le remplacer avant de continuer.</p>@endif
</div></div>
@if($errors->any())<div role="alert" class="flash-error">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
<section class="detail-panel" style="max-width:36rem">
<form method="post" action="{{ route('compte032.mot-de-passe.maj') }}" class="form-panel">
@csrf @method('PUT')
<div class="field"><label for="m032-actuel">Mot de passe actuel</label><input id="m032-actuel" type="password" name="mot_de_passe_actuel" required autocomplete="current-password"></div>
<div class="field"><label for="m032-nouveau">Nouveau mot de passe (12 caractères minimum, avec lettres et chiffres)</label><input id="m032-nouveau" type="password" name="mot_de_passe" required minlength="12" autocomplete="new-password"></div>
<div class="field"><label for="m032-conf">Confirmer le nouveau mot de passe</label><input id="m032-conf" type="password" name="mot_de_passe_confirmation" required minlength="12" autocomplete="new-password"></div>
<button class="primary" type="submit">Changer le mot de passe</button>
</form>
</section>
@endsection
```

### FILE: app/Console/Commands/InstallerGroupeFortitude032.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\InstallationGroupe032;
use Illuminate\Console\Command;

final class InstallerGroupeFortitude032 extends Command
{
    protected $signature = 'fortitude:groupe-installer {--inactives : Créer les sociétés manquantes en état inactif}';
    protected $description = 'Crée les sociétés opérationnelles du groupe qui manquent (Nexora, Argos, Aegis, Sentinel, Asteria, Aurion). Idempotent.';

    public function handle(InstallationGroupe032 $service): int
    {
        $r = $service->installer(! $this->option('inactives'));
        foreach ($r['crees'] as $code) {
            $this->info("Créée : $code");
        }
        foreach ($r['existantes'] as $code) {
            $this->line("Déjà présente (inchangée) : $code");
        }
        $this->line(sprintf('%d société(s) créée(s), %d déjà présente(s).', count($r['crees']), count($r['existantes'])));

        return self::SUCCESS;
    }
}
```

### FILE: app/Console/Commands/CreerUtilisateurFortitude032.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\UtilisateursGroupe032;
use App\Support\CatalogueGroupe032;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Seul moyen d'attribuer un accès groupe (lecture / complet) : amorçage de la direction de la holding. */
final class CreerUtilisateurFortitude032 extends Command
{
    protected $signature = 'fortitude:utilisateur-creer
        {email : Adresse e-mail (identifiant de connexion)}
        {nom : Nom complet}
        {--groupe=aucun : Accès groupe : aucun, lecture ou complet}
        {--societe= : Code de la société pour un rôle local (ex. AURION)}
        {--role= : Rôle local dans cette société (ex. direction)}
        {--appartenance= : Code de la société d\'appartenance (mandats de service)}
        {--genere : Générer un mot de passe temporaire (changement obligatoire à la première connexion)}';
    protected $description = 'Crée un compte utilisateur, y compris un accès groupe pour la direction de la holding.';

    public function handle(UtilisateursGroupe032 $service): int
    {
        try {
            $societe = $this->societeId((string) $this->option('societe'));
            $appartenance = $this->societeId((string) $this->option('appartenance'));
            $role = (string) $this->option('role');
            if (($societe !== null) xor ($role !== '')) {
                $this->error('--societe et --role vont ensemble.');
                return self::FAILURE;
            }
            if ($role !== '' && ! in_array($role, CatalogueGroupe032::ROLES, true)) {
                $this->error('Rôle inconnu. Rôles : '.implode(', ', CatalogueGroupe032::ROLES));
                return self::FAILURE;
            }
            $motDePasse = null;
            if (! $this->option('genere')) {
                if (! $this->input->isInteractive()) {
                    $this->error('Mode non interactif : utilisez --genere.');
                    return self::FAILURE;
                }
                $motDePasse = (string) $this->secret('Mot de passe (12 caractères minimum, lettres et chiffres)');
                if ($motDePasse !== (string) $this->secret('Confirmer le mot de passe')) {
                    $this->error('Les deux mots de passe diffèrent.');
                    return self::FAILURE;
                }
            }
            $cree = $service->creer(null, [
                'nom' => (string) $this->argument('nom'),
                'email' => (string) $this->argument('email'),
                'acces_groupe' => (string) $this->option('groupe'),
                'societe_appartenance_id' => $appartenance,
                'mot_de_passe' => $motDePasse,
            ]);
            if ($societe !== null) {
                $service->attribuerRole(null, $cree['id'], $societe, $role);
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }
            return self::FAILURE;
        }
        $this->info('Compte créé : '.mb_strtolower(trim((string) $this->argument('email'))));
        if ($this->option('genere')) {
            $this->line('Mot de passe temporaire (à changer à la première connexion) : '.$cree['mot_de_passe']);
        }

        return self::SUCCESS;
    }

    private function societeId(string $code): ?int
    {
        if ($code === '') {
            return null;
        }
        $id = DB::table('societes')->where('code', strtoupper($code))->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['societe' => "Société introuvable : $code"]);
        }

        return (int) $id;
    }
}
```

### FILE: tests/TestCase.php | MODE: replace
```php
<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use LogicException;

abstract class TestCase extends BaseTestCase
{
    /**
     * Garde-fou (livraison 032) : plusieurs suites utilisent RefreshDatabase, qui EFFACE toutes les tables de la base
     * configurée. Aucun test ne démarre si la base n'est pas « fortitude_test » : la base de travail « fortitude » ne peut
     * donc plus être vidée par un lancement accidentel (ex. phpunit ou php artisan test sans fichier de configuration dédié).
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $connexion = (string) $app['config']->get('database.default');
        $base = (string) $app['config']->get('database.connections.'.$connexion.'.database');
        if ($base !== 'fortitude_test') {
            throw new LogicException(
                "ARRÊT : les tests ne s'exécutent que sur la base « fortitude_test » (base configurée : « {$base} »). "
                .'Lancez-les avec phpunit.xml ou un fichier phpunit.fortitudeXXX.xml.'
            );
        }

        return $app;
    }
}
```

### FILE: phpunit.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites>
        <testsuite name="Unit"><directory>tests/Unit</directory></testsuite>
        <testsuite name="Feature"><directory>tests/Feature</directory></testsuite>
    </testsuites>
    <php>
        <!-- Configuration de test par défaut : toujours la base fortitude_test, jamais la base de travail. -->
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

### FILE: phpunit.fortitude032.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 032 — Utilisateurs du groupe et installation des sociétés">
        <file>tests/Feature/UtilisateursGroupe032FeatureTest.php</file>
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

### FILE: tests/Feature/UtilisateursGroupe032FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\InstallationGroupe032;
use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\Concerns\CompteurSocietes024;
use Tests\TestCase;

final class UtilisateursGroupe032FeatureTest extends TestCase
{
    private bool $transactionOuverte = false;
    private int $societe;
    private User $admin;
    private User $directionLocale;
    private User $lecteurGroupe;

    protected function setUp(): void
    {
        parent::setUp();
        $config = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || ! is_array($config) || ($config['database'] ?? '') !== 'fortitude_test'
            || ($config['username'] ?? '') !== 'fortitude_test_user' || (string) ($config['port'] ?? '') !== '3307'
            || ! in_array($config['host'] ?? '', ['127.0.0.1', 'localhost'], true)) {
            throw new LogicException('ARRÊT : tests 032 réservés à fortitude_test.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test' || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : connexion MySQL de test non reconnue.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'security_events'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Table manquante pour les tests 032 : '.$table);
            }
        }
        if (! Schema::hasColumn('users', 'doit_changer_mot_de_passe')) {
            throw new LogicException('Migration 032 non appliquée sur fortitude_test (php artisan migrate --env=testing).');
        }
        DB::beginTransaction();
        $this->transactionOuverte = true;
        $this->societe = (int) DB::table('societes')->insertGetId(['id' => 232, 'code' => 'T032A', 'nom' => 'Société test 032', 'actif' => 1]);
        $this->admin = $this->utilisateur('admin032', 'complet');
        $this->directionLocale = $this->utilisateur('local032', 'aucun');
        $this->lecteurGroupe = $this->utilisateur('lecteurgroupe032', 'lecture');
        DB::table('user_societes')->insert(['user_id' => $this->directionLocale->id, 'societe_id' => $this->societe, 'role' => 'direction']);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->transactionOuverte) {
                while (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            }
        } finally {
            $this->transactionOuverte = false;
            CompteurSocietes024::restaurer();
            parent::tearDown();
        }
    }

    private function utilisateur(string $nom, string $groupe, bool $temporaire = false): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom' => $nom, 'email' => $nom.'@example.test', 'password_hash' => Hash::make('MotDePasseTest032'),
            'acces_groupe' => $groupe, 'actif' => 1, 'doit_changer_mot_de_passe' => $temporaire ? 1 : 0,
        ]);

        return User::query()->findOrFail($id);
    }

    private function connecter(User $user): void
    {
        $this->actingAs($user)->withSession(['societe_active_id' => $this->societe, 'fortitude_mfa_user_id' => $user->id]);
    }

    public function test_installation_cree_les_societes_manquantes_sans_toucher_aux_existantes(): void
    {
        DB::table('societes')->updateOrInsert(['code' => 'AEGIS24'], ['nom' => 'Aegis personnalisée', 'couleur' => '#111111', 'actif' => 1]);
        $premier = (new InstallationGroupe032())->installer();
        self::assertContains('AEGIS24', $premier['existantes']);
        $aegis = DB::table('societes')->where('code', 'AEGIS24')->first();
        self::assertSame('#111111', $aegis->couleur);
        self::assertSame('Aegis personnalisée', $aegis->nom);
        foreach (array_keys(CatalogueGroupe032::SOCIETES) as $code) {
            self::assertTrue(DB::table('societes')->where('code', $code)->exists(), $code);
        }
        $second = (new InstallationGroupe032())->installer();
        self::assertSame([], $second['crees']);
        self::assertCount(6, $second['existantes']);
    }

    public function test_commande_installer_est_idempotente(): void
    {
        $this->artisan('fortitude:groupe-installer')->assertSuccessful();
        $this->artisan('fortitude:groupe-installer')->expectsOutputToContain('0 société(s) créée(s), 6 déjà présente(s).')->assertSuccessful();
    }

    public function test_seule_la_direction_groupe_complet_voit_et_cree_des_comptes(): void
    {
        foreach ([$this->directionLocale, $this->lecteurGroupe] as $intrus) {
            $this->connecter($intrus);
            $this->get('/groupe/utilisateurs')->assertForbidden();
            $this->post('/groupe/utilisateurs', ['nom' => 'Intrus', 'email' => 'intrus032@example.test'])->assertForbidden();
        }
        self::assertFalse(DB::table('users')->where('email', 'intrus032@example.test')->exists());
    }

    public function test_creation_genere_un_mot_de_passe_temporaire_audite_sans_secret(): void
    {
        $this->connecter($this->admin);
        $this->post('/groupe/utilisateurs', [
            'nom' => 'Nouvelle Personne', 'email' => 'Nouvelle032@Example.test',
            'societe_appartenance_id' => $this->societe, 'societe_id' => $this->societe, 'role' => 'lecteur',
        ])->assertRedirect(route('groupe032.utilisateurs'))->assertSessionHas('mot_de_passe_temporaire');
        $temp = session('mot_de_passe_temporaire');
        $ligne = DB::table('users')->where('email', 'nouvelle032@example.test')->first();
        self::assertNotNull($ligne);
        self::assertSame('aucun', $ligne->acces_groupe);
        self::assertSame(1, (int) $ligne->doit_changer_mot_de_passe);
        self::assertTrue(Hash::check($temp['mot_de_passe'], $ligne->password_hash));
        self::assertGreaterThanOrEqual(12, strlen($temp['mot_de_passe']));
        self::assertTrue(DB::table('user_societes')->where(['user_id' => $ligne->id, 'societe_id' => $this->societe, 'role' => 'lecteur'])->exists());
        $audit = DB::table('audit_log')->where('table_name', 'users')->where('row_id', $ligne->id)->get();
        self::assertCount(1, $audit);
        self::assertStringNotContainsString($temp['mot_de_passe'], (string) $audit->first()->apres);
        self::assertStringNotContainsString('password', (string) $audit->first()->apres);
        self::assertTrue(DB::table('security_events')->where('event_type', 'utilisateur.cree')->exists());
    }

    public function test_email_deja_utilise_refuse(): void
    {
        $this->connecter($this->admin);
        $this->post('/groupe/utilisateurs', ['nom' => 'Doublon', 'email' => 'local032@example.test'])->assertSessionHasErrors('email');
    }

    public function test_role_sans_societe_refuse(): void
    {
        $this->connecter($this->admin);
        $this->post('/groupe/utilisateurs', ['nom' => 'Incomplet', 'email' => 'incomplet032@example.test', 'role' => 'direction'])->assertSessionHasErrors('societe_id');
        self::assertFalse(DB::table('users')->where('email', 'incomplet032@example.test')->exists());
    }

    public function test_desactivation_protegee_et_effective(): void
    {
        $this->connecter($this->admin);
        $this->post("/groupe/utilisateurs/{$this->admin->id}/etat", ['actif' => 0])->assertSessionHasErrors('etat');
        self::assertSame(1, (int) DB::table('users')->where('id', $this->admin->id)->value('actif'));

        $this->post("/groupe/utilisateurs/{$this->directionLocale->id}/etat", ['actif' => 0])->assertRedirect();
        self::assertSame(0, (int) DB::table('users')->where('id', $this->directionLocale->id)->value('actif'));
        $this->post("/groupe/utilisateurs/{$this->directionLocale->id}/etat", ['actif' => 1])->assertRedirect();
        self::assertSame(1, (int) DB::table('users')->where('id', $this->directionLocale->id)->value('actif'));
    }

    public function test_dernier_acces_groupe_complet_ne_peut_pas_etre_desactive(): void
    {
        $autre = $this->utilisateur('autreadmin032', 'complet');
        DB::table('users')->where('acces_groupe', 'complet')->whereNotIn('id', [$this->admin->id, $autre->id])->update(['actif' => 0]);
        $this->connecter($this->admin);
        $this->post("/groupe/utilisateurs/{$autre->id}/etat", ['actif' => 0])->assertRedirect();
        $this->connecter($autre);
        $this->post("/groupe/utilisateurs/{$this->admin->id}/etat", ['actif' => 0])->assertSessionHasErrors('etat');
    }

    public function test_reinitialisation_impose_un_nouveau_mot_de_passe(): void
    {
        $this->connecter($this->admin);
        $avant = (string) DB::table('users')->where('id', $this->directionLocale->id)->value('password_hash');
        $this->post("/groupe/utilisateurs/{$this->directionLocale->id}/reinitialiser")->assertRedirect()->assertSessionHas('mot_de_passe_temporaire');
        $ligne = DB::table('users')->where('id', $this->directionLocale->id)->first();
        self::assertNotSame($avant, $ligne->password_hash);
        self::assertSame(1, (int) $ligne->doit_changer_mot_de_passe);
        self::assertTrue(Hash::check(session('mot_de_passe_temporaire')['mot_de_passe'], $ligne->password_hash));
        $this->post("/groupe/utilisateurs/{$this->admin->id}/reinitialiser")->assertSessionHasErrors('etat');
    }

    public function test_compte_a_mot_de_passe_temporaire_est_redirige_puis_libere(): void
    {
        $temp = $this->utilisateur('temp032', 'aucun', true);
        DB::table('user_societes')->insert(['user_id' => $temp->id, 'societe_id' => $this->societe, 'role' => 'lecteur']);
        $this->connecter($temp);
        $this->get('/')->assertRedirect(route('compte032.mot-de-passe'));
        $this->get('/compte/mot-de-passe')->assertOk()->assertSee('temporaire');

        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'faux', 'mot_de_passe' => 'NouveauSolide2026', 'mot_de_passe_confirmation' => 'NouveauSolide2026'])
            ->assertSessionHasErrors('mot_de_passe_actuel');
        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'court1', 'mot_de_passe_confirmation' => 'court1'])
            ->assertSessionHasErrors('mot_de_passe');
        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'MotDePasseTest032', 'mot_de_passe_confirmation' => 'MotDePasseTest032'])
            ->assertSessionHasErrors('mot_de_passe');
        self::assertSame(1, (int) DB::table('users')->where('id', $temp->id)->value('doit_changer_mot_de_passe'));

        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'NouveauSolide2026', 'mot_de_passe_confirmation' => 'NouveauSolide2026'])
            ->assertRedirect(route('tableau-de-bord'));
        $ligne = DB::table('users')->where('id', $temp->id)->first();
        self::assertSame(0, (int) $ligne->doit_changer_mot_de_passe);
        self::assertTrue(Hash::check('NouveauSolide2026', $ligne->password_hash));
        $this->actingAs(User::query()->findOrFail($temp->id))->get('/')->assertOk();
    }

    public function test_compte_lecture_groupe_peut_changer_son_mot_de_passe(): void
    {
        $this->connecter($this->lecteurGroupe);
        $this->put('/compte/mot-de-passe', ['mot_de_passe_actuel' => 'MotDePasseTest032', 'mot_de_passe' => 'AutreSolide2026x', 'mot_de_passe_confirmation' => 'AutreSolide2026x'])
            ->assertRedirect(route('tableau-de-bord'));
    }

    public function test_commande_cree_un_acces_groupe_complet_avec_mot_de_passe_genere(): void
    {
        $this->artisan('fortitude:utilisateur-creer', ['email' => 'Holding032@example.test', 'nom' => 'Direction Holding', '--groupe' => 'complet', '--genere' => true])
            ->expectsOutputToContain('Compte créé : holding032@example.test')->assertSuccessful();
        $ligne = DB::table('users')->where('email', 'holding032@example.test')->first();
        self::assertSame('complet', $ligne->acces_groupe);
        self::assertSame(1, (int) $ligne->doit_changer_mot_de_passe);
    }

    public function test_commande_refuse_mot_de_passe_faible_et_groupe_inconnu(): void
    {
        $this->artisan('fortitude:utilisateur-creer', ['email' => 'faible032@example.test', 'nom' => 'Faible', '--groupe' => 'superadmin', '--genere' => true])->assertFailed();
        self::assertFalse(DB::table('users')->where('email', 'faible032@example.test')->exists());
    }

    public function test_commande_attribue_un_role_local(): void
    {
        $this->artisan('fortitude:utilisateur-creer', ['email' => 'role032@example.test', 'nom' => 'Rôle', '--societe' => 'T032A', '--role' => 'comptable', '--genere' => true])->assertSuccessful();
        $id = (int) DB::table('users')->where('email', 'role032@example.test')->value('id');
        self::assertTrue(DB::table('user_societes')->where(['user_id' => $id, 'societe_id' => $this->societe, 'role' => 'comptable'])->exists());
    }

    public function test_la_page_des_utilisateurs_s_affiche_et_montre_le_mot_de_passe_temporaire_une_seule_fois(): void
    {
        $this->connecter($this->admin);
        $this->get('/groupe/utilisateurs')->assertOk()->assertSee('admin032@example.test')->assertSee('Créer un compte')->assertSee('Utilisateurs');
        $reponse = $this->followingRedirects()->post('/groupe/utilisateurs', ['nom' => 'Affichage', 'email' => 'affichage032@example.test']);
        $reponse->assertOk()->assertSee('Mot de passe temporaire')->assertSee('affichage032@example.test');
        $this->get('/groupe/utilisateurs')->assertOk()->assertDontSee('Mot de passe temporaire');
    }

    public function test_le_menu_propose_le_lien_mot_de_passe_a_tout_utilisateur_connecte(): void
    {
        $this->connecter($this->directionLocale);
        $this->get('/compte/mot-de-passe')->assertOk()->assertSee('Mon mot de passe');
        $this->get('/')->assertOk()->assertSee('Mon mot de passe')->assertDontSee('Utilisateurs du groupe');
    }
}
```

### FILE: apply_nav_032.php | MODE: create
```php
<?php
declare(strict_types=1);
// Livraison 032 : ajoute au menu « Holding et gouvernance » le lien « Utilisateurs » (direction groupe complète)
// et, dans l'en-tête, le lien « Mon mot de passe ». Idempotent, avec sauvegarde dans .fortitude_backups.
$nav = __DIR__.'/resources/views/layouts/navigation019.blade.php';
$app = __DIR__.'/resources/views/layouts/app.blade.php';
foreach ([$nav, $app] as $f) {
    if (! is_file($f)) { fwrite(STDERR, "Fichier introuvable : $f\n"); exit(1); }
}
$dir = __DIR__.'/.fortitude_backups/nav032_'.date('Ymd_His');
$sauve = static function () use ($dir, $nav, $app): void {
    static $fait = false;
    if ($fait) { return; }
    if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
    copy($nav, $dir.'/navigation019.blade.php');
    copy($app, $dir.'/app.blade.php');
    $fait = true;
};
$modifie = 0;

$contenu = (string) file_get_contents($nav);
if (! str_contains($contenu, 'groupe032.utilisateurs')) {
    $ancre = "route('groupe017.index')";
    $lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
    $sortie = []; $insere = false;
    for ($i = 0; $i < count($lignes); $i += 2) {
        $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? '';
        $sortie[] = $ligne.$sep;
        if (! $insere && str_contains($ligne, $ancre) && str_contains($ligne, '<a ')) {
            $fin = $sep !== '' ? $sep : "\n";
            $sortie[] = "            @if((string)(auth()->user()->acces_groupe ?? '') === 'complet')".$fin
                ."                <a href=\"{{ route('groupe032.utilisateurs') }}\" @if(request()->routeIs('groupe032.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Utilisateurs</span></a>".$fin
                ."            @endif".$fin;
            $insere = true;
        }
    }
    if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable (lien « Gouvernance groupe ») : aucune modification.\n"); exit(1); }
    $nouveau = implode('', $sortie);
    $nouveau = str_replace("'groupe017.*', 'direction021l.groupe'", "'groupe017.*', 'groupe032.*', 'direction021l.groupe'", $nouveau);
    $sauve();
    file_put_contents($nav, $nouveau);
    $modifie++;
}

$contenu = (string) file_get_contents($app);
if (! str_contains($contenu, 'compte032.mot-de-passe')) {
    $ancre = "<form method=\"post\" action=\"{{ route('deconnexion') }}\">";
    if (substr_count($contenu, $ancre) !== 1) { fwrite(STDERR, "Ancre de l'en-tête introuvable ou ambiguë : aucune modification de app.blade.php.\n"); exit(1); }
    $lien = "<a class=\"button-link\" href=\"{{ route('compte032.mot-de-passe') }}\">Mon mot de passe</a>\n                ";
    $sauve();
    file_put_contents($app, str_replace($ancre, $lien.$ancre, $contenu));
    $modifie++;
}
echo $modifie === 0 ? "Menus déjà à jour.\n" : "Menus mis à jour ($modifie fichier(s)). Sauvegarde : $dir\n";
```
