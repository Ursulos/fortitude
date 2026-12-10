# FORTITUDE — LIVRAISON 022 : MODULES ET RESTRICTIONS PAR SOCIÉTÉ

**Prérequis :** livraisons 021-I, J, K (+ K-A), L installées. Ce patch remplace `routes/web.php` et `resources/views/layouts/navigation019.blade.php` issus de la 021-L : sauvegarder toute personnalisation locale et fusionner si nécessaire.

**Portée :** 14 modules métiers activables par société, droits restrictifs par rôle local (héritage / lecture seule / bloqué), blocage des URLs directes par middleware, administration uniquement direction groupe complète, audit et tests isolés.

**Sécurité :** un module activé ne confère aucun droit nouveau. Les Policies et contrôles métier préexistants restent applicables. Une société avec un module désactivé bloque les routes métier correspondantes pour tout utilisateur, y compris groupe complet. La lecture groupe ne modifie jamais de données. L'interface Holding et les agrégats historiques ne sont pas masqués par ces interrupteurs locaux ; gouvernance Holding reste inchangée. Les 2 tables de configuration ne stockent aucune donnée financière.

**Initialisation :** aucun module n'est désactivé par défaut et aucune restriction de rôle n'est définie par défaut : comportement identique à l'existant après migration. Ne désactiver que selon la décision métier. Si les tables ne sont pas encore migrées, les routes métier protégées répondent 503 (fail closed).

**Recette :** `vendor\bin\phpunit -c phpunit.fortitude022.xml` (5 unitaires et 6 intégration), DB test gardée, fixtures temporaires rollback. Vérifier `php artisan view:cache` et les URLs après migration test, puis sauvegarde avant migration principale.

### FILE: database/migrations/2026_11_01_022200_create_modules_roles_022.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('modules_societes_022', function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('module', 40);
            $table->boolean('actif')->default(true);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'module'], 'uq_modules_societes_022');
            $table->foreign('societe_id')->references('id')->on('societes')->cascadeOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
        Schema::create('restrictions_roles_modules_022', function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('role', 30);
            $table->string('module', 40);
            $table->string('restriction', 10);
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();
            $table->unique(['societe_id', 'role', 'module'], 'uq_restrictions_roles_022');
            $table->foreign('societe_id')->references('id')->on('societes')->cascadeOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restrictions_roles_modules_022');
        Schema::dropIfExists('modules_societes_022');
    }
};
```

### FILE: app/Support/ModulesSocietes022.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Http\Request;

/** Restrictions complémentaires aux Policies existantes, jamais une attribution de droit. */
final class ModulesSocietes022
{
    public const ROLES = ['direction','comptable','recouvrement','commercial','stock','lecteur'];

    public const MODULES = [
        'clients' => 'Clients et agences',
        'commercial' => 'Prospection et performance commerciale',
        'contrats' => 'Contrats et échéances',
        'catalogue' => 'Catalogue produits et services',
        'stock' => 'Stock et matériel clients',
        'resiliations' => 'Résiliations et restitutions',
        'facturation' => 'Factures, encaissements et avoirs',
        'fournisseurs' => 'Fournisseurs',
        'tresorerie' => 'Trésorerie et rapprochements bancaires',
        'resultats' => 'Résultat de gestion provisoire',
        'recouvrement' => 'Recouvrement et pilotage financier',
        'operations' => 'SAV et réclamations',
        'travail' => 'Tâches et notifications',
        'importations' => 'Centre d’importation et reprise de données',
    ];

    /** Les routes Holding, sécurité, tableau de bord, changement de société et administration sont hors commutateur. */
    public static function moduleRoute(?string $route): ?string
    {
        if ($route === null || in_array($route, ['resultats021h.groupe', 'direction021l.groupe'], true)) {
            return null;
        }
        $patterns = [
            'clients' => ['clients.', 'agences019.'],
            'commercial' => ['commercial.', 'performance021k.'],
            'contrats' => ['contrats.'],
            'catalogue' => ['catalogue021.'],
            'stock' => ['stock021i.'],
            'resiliations' => ['resiliations021j.'],
            'facturation' => ['factures.', 'encaissements.', 'avoirs.', 'statistiques.'],
            'fournisseurs' => ['fournisseurs.'],
            'tresorerie' => ['tresorerie.', 'tresorerie021f.', 'tresorerie021g.', 'rapprochement.'],
            'resultats' => ['resultats021h.'],
            'recouvrement' => ['recouvrement.', 'pilotage021c.'],
            'operations' => ['operations.', 'reclamations.'],
            'travail' => ['travail018.'],
            'importations' => ['imports020.', 'imports-financiers.'],
        ];
        foreach ($patterns as $module => $prefixes) {
            foreach ($prefixes as $prefix) {
                if (str_starts_with($route, $prefix)) {
                    return $module;
                }
            }
        }
        return null;
    }

    public static function installationDisponible(): bool
    {
        return Schema::hasTable('modules_societes_022') && Schema::hasTable('restrictions_roles_modules_022');
    }

    public static function autorise(User $user, string $module, bool $ecriture = false): bool
    {
        if (! (bool) $user->actif || ! array_key_exists($module, self::MODULES)) {
            return false;
        }
        // Cache strictement lié à la requête HTTP : pas de cache entre sociétés ou sessions.
        $attributs = request()->attributes;
        $societeCle = 'm22.societe.'.(int) $user->id;
        if (! $attributs->has($societeCle)) {
            $attributs->set($societeCle, SocieteActive::id($user));
        }
        $societe = (int) $attributs->get($societeCle);
        $cle = 'm22.acces.'.(int) $user->id.'.'.$societe.'.'.$module.'.'.(int) $ecriture;
        if ($attributs->has($cle)) {
            return (bool) $attributs->get($cle);
        }
        $autorise = self::autoriseDansSociete($user, $societe, $module, $ecriture);
        $attributs->set($cle, $autorise);
        return $autorise;
    }

    public static function autoriseDansSociete(User $user, int $societe, string $module, bool $ecriture = false): bool
    {
        if (! (bool) $user->actif || $societe < 1 || ! array_key_exists($module, self::MODULES)) {
            return false;
        }
        if (! self::installationDisponible()) {
            // Ne jamais autoriser tacitement une fonctionnalité protégée avec un schéma incomplet.
            return false;
        }
        $actif = DB::table('modules_societes_022')->where('societe_id', $societe)
            ->where('module', $module)->value('actif');
        if ($actif !== null && ! (bool) $actif) {
            return false;
        }
        if ($user->acces_groupe === 'lecture') {
            return ! $ecriture;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        $roles = DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', $societe)->pluck('role')->all();
        if ($roles === []) {
            return false;
        }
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

    public static function accesRoute(Request $request): bool
    {
        $module = self::moduleRoute($request->route()?->getName());
        if ($module === null) {
            return true;
        }
        $user = $request->user();
        return $user instanceof User && self::autorise($user, $module,
            ! in_array($request->method(), ['GET', 'HEAD'], true));
    }
}
```

### FILE: app/Http/Middleware/VerifierModuleSociete022.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ModulesSocietes022;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class VerifierModuleSociete022
{
    public function handle(Request $request, Closure $next): Response
    {
        $module = ModulesSocietes022::moduleRoute($request->route()?->getName());
        if ($module !== null && ! ModulesSocietes022::installationDisponible()) {
            abort(503, 'Configuration des modules indisponible : migration 022 à effectuer.');
        }
        if (! ModulesSocietes022::accesRoute($request)) {
            abort(403, 'Module désactivé ou accès restreint pour cette société.');
        }
        return $next($request);
    }
}
```

### FILE: app/Http/Requests/ModifierModuleSociete022Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\ModulesSocietes022;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ModifierModuleSociete022Request extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->actif && $this->user()?->acces_groupe === 'complet';
    }

    public function rules(): array
    {
        return [
            'societe_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'module' => ['required', Rule::in(array_keys(ModulesSocietes022::MODULES))],
            'actif' => ['required', 'boolean'],
        ];
    }
}
```

### FILE: app/Http/Requests/ModifierRestrictionRole022Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\ModulesSocietes022;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ModifierRestrictionRole022Request extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->actif && $this->user()?->acces_groupe === 'complet';
    }

    public function rules(): array
    {
        return [
            'societe_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'module' => ['required', Rule::in(array_keys(ModulesSocietes022::MODULES))],
            'role' => ['required', Rule::in(ModulesSocietes022::ROLES)],
            'restriction' => ['required', Rule::in(['heritage','lecture','bloque'])],
        ];
    }
}
```

### FILE: app/Services/AdministrationModules022.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Modifications atomiques et journalisées ; ne touche pas aux données métier. */
final class AdministrationModules022
{
    public function module(User $acteur, int $societe, string $module, bool $actif): void
    {
        DB::transaction(function () use ($acteur, $societe, $module, $actif): void {
            $this->verifierSociete($societe);
            $avant = DB::table('modules_societes_022')->where('societe_id', $societe)
                ->where('module', $module)->lockForUpdate()->first();
            DB::table('modules_societes_022')->updateOrInsert(
                ['societe_id' => $societe, 'module' => $module],
                ['actif' => $actif ? 1 : 0, 'updated_by' => $acteur->id,
                    'updated_at' => now(), 'created_at' => $avant?->created_at ?? now()]
            );
            $apres = ['module' => $module, 'actif' => $actif];
            $this->auditer($acteur, $societe, 'modules_societes_022',
                ['module' => $module, 'actif' => $avant === null ? true : (bool) $avant->actif], $apres);
        });
    }

    public function restriction(User $acteur, int $societe, string $module, string $role, string $restriction): void
    {
        DB::transaction(function () use ($acteur, $societe, $module, $role, $restriction): void {
            $this->verifierSociete($societe);
            $avant = DB::table('restrictions_roles_modules_022')->where('societe_id', $societe)
                ->where('module', $module)->where('role', $role)->lockForUpdate()->first();
            if ($restriction === 'heritage') {
                DB::table('restrictions_roles_modules_022')->where('societe_id', $societe)
                    ->where('module', $module)->where('role', $role)->delete();
            } else {
                DB::table('restrictions_roles_modules_022')->updateOrInsert(
                    ['societe_id' => $societe, 'module' => $module, 'role' => $role],
                    ['restriction' => $restriction, 'updated_by' => $acteur->id,
                        'updated_at' => now(), 'created_at' => $avant?->created_at ?? now()]
                );
            }
            $this->auditer($acteur, $societe, 'restrictions_roles_modules_022',
                ['role' => $role, 'module' => $module, 'restriction' => $avant?->restriction ?? 'heritage'],
                ['role' => $role, 'module' => $module, 'restriction' => $restriction]);
        });
    }

    private function verifierSociete(int $societe): void
    {
        abort_unless(DB::table('societes')->where('id', $societe)->lockForUpdate()->exists(), 404);
    }

    private function auditer(User $acteur, int $societe, string $table, array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => $table,
            'row_id' => $societe, 'action' => 'update',
            'avant' => json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }
}
```

### FILE: app/Http/Controllers/ModulesSocietes022Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\ModifierModuleSociete022Request;
use App\Http\Requests\ModifierRestrictionRole022Request;
use App\Services\AdministrationModules022;
use App\Support\ModulesSocietes022;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class ModulesSocietes022Controller extends Controller
{
    public function index(Request $request): View
    {
        abort_unless((bool) $request->user()?->actif && $request->user()?->acces_groupe === 'complet', 403);
        $societes = DB::table('societes')->orderBy('nom')->get(['id','code','nom','actif']);
        $societe = $request->integer('societe');
        if ($societe < 1) {
            $societe = (int) ($societes->first()?->id ?? 0);
        }
        abort_unless($societes->contains('id', $societe), 404);
        $modules = DB::table('modules_societes_022')->where('societe_id', $societe)
            ->pluck('actif','module')->all();
        $restrictions = DB::table('restrictions_roles_modules_022')->where('societe_id', $societe)
            ->get(['module', 'role', 'restriction'])->keyBy(
                static fn(object $r): string => $r->module.'|'.$r->role
            );
        return view('modules022.index', [
            'societes' => $societes, 'societe' => $societe,
            'catalogue' => ModulesSocietes022::MODULES, 'roles' => ModulesSocietes022::ROLES,
            'modulesActifs' => $modules, 'restrictions' => $restrictions,
        ]);
    }

    public function changerModule(ModifierModuleSociete022Request $request, AdministrationModules022 $service): RedirectResponse
    {
        $data = $request->validated();
        $service->module($request->user(), (int) $data['societe_id'],
            $data['module'], (bool) $data['actif']);
        return redirect()->route('modules022.index', ['societe' => $data['societe_id']])
            ->with('succes', 'Activation du module mise à jour.');
    }

    public function changerRestriction(ModifierRestrictionRole022Request $request, AdministrationModules022 $service): RedirectResponse
    {
        $data = $request->validated();
        $service->restriction($request->user(), (int) $data['societe_id'],
            $data['module'], $data['role'], $data['restriction']);
        return redirect()->route('modules022.index', ['societe' => $data['societe_id']])
            ->with('succes', 'Restriction du rôle mise à jour.');
    }
}
```

### FILE: public/css/fortitude022.css | MODE: create
```css
/* Administration sobre des modules et habilitations restrictives. */
.m22-page{max-width:1200px;margin:auto;padding:25px 20px 60px;color:#253346}
.m22-page h1{font-size:1.65rem;margin:0 0 8px;font-weight:760}
.m22-note{color:#59687b;font-size:.91rem;line-height:1.55}
.m22-panel{background:#fff;border:1px solid #dde2e7;border-radius:9px;padding:18px;margin-top:17px}
.m22-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(255px,1fr));gap:10px;margin-top:14px}
.m22-row{border:1px solid #e1e6eb;border-radius:7px;padding:13px}
.m22-row strong{display:block;font-size:.91rem;min-height:35px}
.m22-row form{display:flex;gap:9px;align-items:center;justify-content:space-between;margin-top:9px}
.m22-page button{border:1px solid #233852;background:#243e61;color:#fff;border-radius:6px;padding:8px 12px;cursor:pointer}
.m22-page select{border:1px solid #ccd5dc;border-radius:6px;padding:8px;background:#fff;color:#253346;max-width:100%}
.m22-page details{border:1px solid #e0e5ea;border-radius:7px;margin:8px 0;padding:12px}
.m22-page summary{cursor:pointer;font-weight:650}
.m22-table{width:100%;border-collapse:collapse;margin-top:12px;font-size:.9rem}
.m22-table td,.m22-table th{border-bottom:1px solid #e9ecef;padding:10px;text-align:left}
.m22-table th{color:#607083;font-size:.78rem;text-transform:uppercase;letter-spacing:.025em}
.m22-table form{display:flex;gap:8px;align-items:center}
@media(max-width:720px){.m22-table th:nth-child(2),.m22-table td:nth-child(2){display:none}.m22-page{padding:16px 10px}.m22-table form{flex-wrap:wrap}}
```

### FILE: resources/views/modules022/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Modules et habilitations par société')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude022.css') }}">
<main class="m22-page">
    <h1>Modules et habilitations par société</h1>
    <p class="m22-note">Configuration réservée à la direction groupe. Les choix ne donnent jamais de nouveaux droits : ils limitent les permissions existantes. La lecture groupe reste sans écriture.</p>
    <section class="m22-panel">
        <form method="GET" action="{{ route('modules022.index') }}">
            <label for="m22-societe">Société à configurer</label>
            <select id="m22-societe" name="societe" required>
                @foreach($societes as $item)
                    <option value="{{ $item->id }}" @selected((int)$societe === (int)$item->id)>{{ $item->nom }} ({{ $item->code }}){{ $item->actif ? '' : ' — inactive' }}</option>
                @endforeach
            </select>
            <button type="submit">Afficher</button>
        </form>
    </section>
    @if(session('succes'))<p role="status" class="m22-note">{{ session('succes') }}</p>@endif
    <section class="m22-panel">
        <h2>Modules disponibles</h2>
        <p class="m22-note">La désactivation bloque les pages et actions du module pour cette société, y compris les URLs directes. Les données existantes restent conservées.</p>
        <div class="m22-grid">
            @foreach($catalogue as $code => $libelle)
                @php $actif = !array_key_exists($code, $modulesActifs) || (bool)$modulesActifs[$code]; @endphp
                <div class="m22-row"><strong>{{ $libelle }}</strong>
                    <form method="POST" action="{{ route('modules022.module') }}">
                        @csrf
                        <input type="hidden" name="societe_id" value="{{ $societe }}">
                        <input type="hidden" name="module" value="{{ $code }}">
                        <select name="actif" aria-label="État du module {{ $libelle }}">
                            <option value="1" @selected($actif)>Activé</option>
                            <option value="0" @selected(!$actif)>Désactivé</option>
                        </select>
                        <button type="submit">Enregistrer</button>
                    </form>
                </div>
            @endforeach
        </div>
    </section>
    <section class="m22-panel">
        <h2>Restrictions par rôle</h2>
        <p class="m22-note"><strong>Héritage</strong> : droits historiques de Fortitude ; <strong>Lecture seule</strong> : bloque toute écriture dans ce module ; <strong>Bloqué</strong> : interdit lecture et écriture. Un utilisateur possédant plusieurs rôles conserve l'accès le plus favorable parmi ses rôles. L'administration Holding conserve ses droits de gestion.</p>
        @foreach($catalogue as $code => $libelle)
            <details>
                <summary>{{ $libelle }}</summary>
                <table class="m22-table"><thead><tr><th>Rôle local</th><th>Module</th><th>Restriction</th></tr></thead><tbody>
                    @foreach($roles as $role)
                        @php $restriction = $restrictions->get($code.'|'.$role)?->restriction ?? 'heritage'; @endphp
                        <tr>
                            <td>{{ ucfirst($role) }}</td><td>{{ $libelle }}</td>
                            <td><form method="POST" action="{{ route('modules022.restriction') }}">
                                @csrf
                                <input type="hidden" name="societe_id" value="{{ $societe }}">
                                <input type="hidden" name="module" value="{{ $code }}">
                                <input type="hidden" name="role" value="{{ $role }}">
                                <select name="restriction" aria-label="Restriction {{ $role }} — {{ $libelle }}">
                                    <option value="heritage" @selected($restriction === 'heritage')>Héritage</option>
                                    <option value="lecture" @selected($restriction === 'lecture')>Lecture seule</option>
                                    <option value="bloque" @selected($restriction === 'bloque')>Bloqué</option>
                                </select>
                                <button type="submit">Enregistrer</button>
                            </form></td>
                        </tr>
                    @endforeach
                </tbody></table>
            </details>
        @endforeach
    </section>
</main>
@endsection
```

### FILE: routes/web.php | MODE: replace
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\Auth\ConnexionController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierModuleSociete022;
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
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class])->group(function (): void {
    Route::get('/', TableauDeBordController::class)->name('tableau-de-bord');
    Route::post('/societe', [SocieteController::class, 'changer'])->name('societe.changer');

    // ADMINISTRATION-MODULES-022 : uniquement direction groupe complète, MFA et CSRF.
    Route::middleware('throttle:20,1')->group(function (): void {
        Route::get('/groupe/modules', [\App\Http\Controllers\ModulesSocietes022Controller::class, 'index'])
            ->name('modules022.index');
        Route::post('/groupe/modules/activation', [\App\Http\Controllers\ModulesSocietes022Controller::class, 'changerModule'])
            ->middleware('throttle:10,1')->name('modules022.module');
        Route::post('/groupe/modules/restriction', [\App\Http\Controllers\ModulesSocietes022Controller::class, 'changerRestriction'])
            ->middleware('throttle:10,1')->name('modules022.restriction');
    });

    // ROUTES-DIRECTION-021L : lecture seule, accès direction locale ou holding autorisée.
    Route::get('/direction/pilotage', [\App\Http\Controllers\PilotageDirection021LController::class,'index'])
        ->middleware('throttle:25,1')->name('direction021l.index');
    Route::get('/direction/groupe', [\App\Http\Controllers\PilotageDirection021LController::class,'groupe'])
        ->middleware('throttle:15,1')->name('direction021l.groupe');

    // ROUTES-PERFORMANCE-021K : lecture commerciale et écriture réservée à la direction.
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::get('/commercial/performance', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'index'])
            ->name('performance021k.index');
        Route::post('/commercial/performance/commerciaux', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'commercial'])
            ->middleware('throttle:10,1')->name('performance021k.commercial');
        Route::post('/commercial/performance/objectifs', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'objectif'])
            ->middleware('throttle:10,1')->name('performance021k.objectif');
        Route::post('/commercial/performance/attributions', [\App\Http\Controllers\PerformanceCommerciale021KController::class,'attribution'])
            ->middleware('throttle:10,1')->name('performance021k.attribution');
    });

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

### FILE: resources/views/layouts/navigation019.blade.php | MODE: replace
```blade
<a class="nav-home-019" href="{{ route('tableau-de-bord') }}" @if(request()->routeIs('tableau-de-bord')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau de bord</span></a>
@if(\App\Support\AccesDirection021L::societe(auth()->user()))
<a class="nav-home-019" href="{{ route('direction021l.index') }}" @if(request()->routeIs('direction021l.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage de direction</span></a>
@endif
@if(\App\Support\AccesHolding::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('holding.*', 'groupe017.*', 'direction021l.groupe')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'group'])<span>Holding et gouvernance</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('direction021l.groupe') }}" @if(request()->routeIs('direction021l.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif de direction</span></a>
            <a href="{{ route('holding.index') }}" @if(request()->routeIs('holding.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Vue Holding</span></a>
            <a href="{{ route('groupe017.index') }}" @if(request()->routeIs('groupe017.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Gouvernance groupe</span></a>
            @if((string)(auth()->user()->acces_groupe ?? '') === 'complet')
                <a href="{{ route('modules022.index') }}" @if(request()->routeIs('modules022.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Modules et habilitations</span></a>
            @endif
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Client::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients'))
    <details class="nav-group-019" @if(request()->routeIs('clients.*', 'agences019.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients et agences</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients')) <a href="{{ route('clients.index') }}" @if(request()->routeIs('clients.index', 'clients.show', 'clients.360', 'clients.edit', 'clients.create')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients 360°</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients')) <a href="{{ route('agences019.index') }}" @if(request()->routeIs('agences019.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'agency'])<span>Agences</span></a> @endif
            @can('import', \App\Models\Client::class)@if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients')) <a href="{{ route('clients.import') }}">@include('layouts.icon019b', ['name' => 'import'])<span>Importer des clients</span></a> @endif@endcan
        </div>
    </details>
    @endif
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('import', \App\Models\Client::class)
    || \App\Support\AccesComptable::ecrire(auth()->user())
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Client::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'importations'))
    <details class="nav-group-019" @if(request()->routeIs('imports020.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'import'])<span>Importation des données</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'importations')) <a href="{{ route('imports020.index') }}" @if(request()->routeIs('imports020.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Centre d'importation</span></a> @endif
        </div>
    </details>
    @endif
@endif
@can('viewAny', \App\Models\Prospect::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'contrats'))
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*', 'performance021k.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href="{{ route('performance021k.index') }}" @if(request()->routeIs('performance021k.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Performance des commerciaux</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'contrats')) <a href="{{ route('contrats.index') }}" @if(request()->routeIs('contrats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Contrats · Échéances</span></a> @endif
        </div>
    </details>
    @endif
@endcan
@if(\App\Support\AccesStock021I::voir(auth()->user()))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'stock') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'resiliations'))
    <details class="nav-group-019" @if(request()->routeIs('stock021i.*','resiliations021j.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stocks et équipements</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'stock')) <a href="{{ route('stock021i.index') }}" @if(request()->routeIs('stock021i.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stock · Matériel chez les clients</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'resiliations')) <a href="{{ route('resiliations021j.index') }}" @if(request()->routeIs('resiliations021j.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Résiliations · Retours de matériel</span></a> @endif
        </div>
    </details>
    @endif
@endif
@if(\App\Support\AccesCatalogue021::voir(auth()->user()))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'catalogue'))
    <details class="nav-group-019" @if(request()->routeIs('catalogue021.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Catalogue commercial</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'catalogue')) <a href="{{ route('catalogue021.index') }}" @if(request()->routeIs('catalogue021.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Produits · Services · Tarifs</span></a> @endif
        </div>
    </details>
    @endif
@endif
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\FactureFournisseur::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\PrevisionTresorerie::class))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'fournisseurs') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'resultats'))
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','tresorerie021g.*','resultats021h.*','fournisseurs.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'finance'])<span>Finance et trésorerie</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\Facture::class)
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('factures.index') }}" @if(request()->routeIs('factures.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('encaissements.index') }}" @if(request()->routeIs('encaissements.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Encaissements</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('encaissements.a-creer') }}" @if(request()->routeIs('encaissements.a-creer')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures à créer</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('avoirs.index') }}" @if(request()->routeIs('avoirs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Avoirs</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('rapprochement.index') }}" @if(request()->routeIs('rapprochement.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'link'])<span>Rapprochement</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('statistiques.periode') }}" @if(request()->routeIs('statistiques.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Statistiques par période</span></a> @endif
            @can('create', \App\Models\Facture::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'importations')) <a href="{{ route('imports-financiers.index') }}" @if(request()->routeIs('imports-financiers.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Importer les écritures</span></a> @endif
            @endcan
            @endcan
            @can('viewAny', \App\Models\FactureFournisseur::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'fournisseurs')) <a href="{{ route('fournisseurs.index') }}" @if(request()->routeIs('fournisseurs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'truck'])<span>Factures fournisseurs</span></a> @endif
            @endcan
            @can('viewAny', \App\Models\PrevisionTresorerie::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('tresorerie.index') }}" @if(request()->routeIs('tresorerie.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Trésorerie</span></a> @endif
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('tresorerie021f.index') }}" @if(request()->routeIs('tresorerie021f.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Décaissements réalisés</span></a> @endif
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('tresorerie021g.index') }}" @if(request()->routeIs('tresorerie021g.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Soldes et rapprochements</span></a> @endif
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'resultats')) <a href="{{ route('resultats021h.index') }}" @if(request()->routeIs('resultats021h.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Résultat de gestion</span></a> @endif
                @if(in_array((string)(auth()->user()->acces_groupe ?? ''),['lecture','complet'],true))
                    <a href="{{ route('resultats021h.groupe') }}" @if(request()->routeIs('resultats021h.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif résultats groupe</span></a>
                @endif
            @endcan
        </div>
    </details>
    @endif
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement'))
    <details class="nav-group-019" @if(request()->routeIs('recouvrement.*','pilotage021c.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wallet'])<span>Recouvrement</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('recouvrement.index') }}" @if(request()->routeIs('recouvrement.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Situation clients</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('pilotage021c.index') }}" @if(request()->routeIs('pilotage021c.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage financier avancé</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">@include('layouts.icon019b', ['name' => 'wallet'])<span>Relances à faire</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('recouvrement.rapport') }}" @if(request()->routeIs('recouvrement.rapport')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Compte rendu journalier</span></a> @endif
        </div>
    </details>
    @endif
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Reclamation::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\TicketService::class))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations'))
    <details class="nav-group-019" @if(request()->routeIs('operations.*','reclamations.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Service et opérations</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\TicketService::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('operations.index') }}" @if(request()->routeIs('operations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>SAV · Interventions · Maintenance</span></a> @endif
            @endcan
            @can('viewAny', \App\Models\Reclamation::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('reclamations.index') }}" @if(request()->routeIs('reclamations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'alert'])<span>Réclamations clients</span></a> @endif
            @endcan
        </div>
    </details>
    @endif
@endif
@can('viewAny', \App\Models\TacheOperationnelle::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'travail'))
    <details class="nav-group-019" @if(request()->routeIs('travail018.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'tasks'])<span>Mon travail</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'travail')) <a href="{{ route('travail018.index') }}" @if(request()->routeIs('travail018.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Tâches · Notifications</span></a> @endif
        </div>
    </details>
    @endif
@endcan
```

### FILE: tests/Unit/ModulesSocietes022UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ModulesSocietes022;
use PHPUnit\Framework\TestCase;

final class ModulesSocietes022UnitTest extends TestCase
{
    public function test_routes_stock_et_resiliations_separees(): void
    {
        self::assertSame('stock', ModulesSocietes022::moduleRoute('stock021i.mouvement'));
        self::assertSame('resiliations', ModulesSocietes022::moduleRoute('resiliations021j.restituer'));
        self::assertSame('commercial', ModulesSocietes022::moduleRoute('performance021k.objectif'));
        self::assertSame('contrats', ModulesSocietes022::moduleRoute('contrats.planifier'));
    }

    public function test_routes_financieres_mappage_precis(): void
    {
        self::assertSame('facturation', ModulesSocietes022::moduleRoute('factures.store'));
        self::assertSame('recouvrement', ModulesSocietes022::moduleRoute('pilotage021c.index'));
        self::assertSame('tresorerie', ModulesSocietes022::moduleRoute('tresorerie021g.index'));
        self::assertSame('resultats', ModulesSocietes022::moduleRoute('resultats021h.store'));
        self::assertSame('importations', ModulesSocietes022::moduleRoute('imports020.confirmer'));
    }

    public function test_routes_holding_societe_et_securite_hors_modules_locaux(): void
    {
        foreach (['tableau-de-bord','societe.changer','holding.index','groupe017.index',
            'direction021l.groupe','resultats021h.groupe','modules022.index','mfa.verifier'] as $route) {
            self::assertNull(ModulesSocietes022::moduleRoute($route));
        }
    }

    public function test_tous_les_modules_sont_distincts_et_valides(): void
    {
        self::assertCount(14, ModulesSocietes022::MODULES);
        self::assertCount(6, ModulesSocietes022::ROLES);
        self::assertNotContains('', array_values(ModulesSocietes022::MODULES));
    }

    public function test_route_inconnue_ne_donne_aucune_porte_privilegiee(): void
    {
        self::assertNull(ModulesSocietes022::moduleRoute('autre.quelconque'));
        self::assertNull(ModulesSocietes022::moduleRoute(null));
    }
}
```

### FILE: tests/Feature/ModulesSocietes022FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\VerifierModuleSociete022;
use App\Models\User;
use App\Services\AdministrationModules022;
use App\Support\ModulesSocietes022;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class ModulesSocietes022FeatureTest extends TestCase
{
    private int $societeA;
    private int $societeB;
    private User $administrateur;
    private User $local;
    private User $lecteurGroupe;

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
            throw new \LogicException('ARRÊT : la suite 022 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'user_societes', 'modules_societes_022',
            'restrictions_roles_modules_022', 'audit_log'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 2; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert([
                    'id' => $i, 'code' => 'T022'.$i,
                    'nom' => 'Société de test 022 '.$i, 'actif' => 1,
                ]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 2) {
            throw new \LogicException('Deux identifiants temporaires sont nécessaires pour 022.');
        }
        [$this->societeA, $this->societeB] = $ids;
        $this->administrateur = $this->creerUtilisateur('complet');
        $this->local = $this->creerUtilisateur('aucun');
        $this->lecteurGroupe = $this->creerUtilisateur('lecture');
        DB::table('user_societes')->insert([
            'user_id' => $this->local->id, 'societe_id' => $this->societeA, 'role' => 'stock',
        ]);
        session()->put('societe_active_id', $this->societeA);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function creerUtilisateur(string $groupe): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 022',
            'email' => 'test022'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest022!', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    public function test_module_desactive_bloque_meme_direction_groupe(): void
    {
        app(AdministrationModules022::class)->module($this->administrateur, $this->societeA, 'stock', false);
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->administrateur, $this->societeA, 'stock'));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock'));
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->administrateur, $this->societeB, 'stock'));
    }

    public function test_lecture_seule_interdit_les_ecritures_stock_sans_bloquer_lecture(): void
    {
        app(AdministrationModules022::class)->restriction($this->administrateur,
            $this->societeA, 'stock', 'stock', 'lecture');
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock'));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock', true));
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'resiliations'));
    }

    public function test_role_bloque_puis_retour_heritage_et_audit(): void
    {
        $service = app(AdministrationModules022::class);
        $service->restriction($this->administrateur, $this->societeA, 'stock', 'stock', 'bloque');
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock'));
        $service->restriction($this->administrateur, $this->societeA, 'stock', 'stock', 'heritage');
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->local, $this->societeA, 'stock', true));
        self::assertSame(2, DB::table('audit_log')->where('societe_id', $this->societeA)
            ->where('table_name', 'restrictions_roles_modules_022')->count());
        self::assertSame(0, DB::table('restrictions_roles_modules_022')->where('societe_id', $this->societeA)->count());
    }

    public function test_lecture_groupe_et_societes_separees(): void
    {
        self::assertTrue(ModulesSocietes022::autoriseDansSociete($this->lecteurGroupe,
            $this->societeA, 'clients'));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->lecteurGroupe,
            $this->societeB, 'clients', true));
        self::assertFalse(ModulesSocietes022::autoriseDansSociete($this->local,
            $this->societeB, 'stock'));
    }

    public function test_middleware_verifie_routes_et_bloque_url_directe(): void
    {
        app(AdministrationModules022::class)->module($this->administrateur, $this->societeA, 'stock', false);
        $route = app('router')->getRoutes()->getByName('stock021i.index');
        self::assertNotNull($route);
        self::assertContains(VerifierModuleSociete022::class,
            app('router')->getRoutes()->getByName('stock021i.index')->gatherMiddleware());
        $request = Request::create('/stock', 'GET');
        $request->setRouteResolver(static fn() => $route);
        $request->setUserResolver(fn() => $this->administrateur);
        $this->expectException(HttpException::class);
        (new VerifierModuleSociete022())->handle($request, static fn() => response('OK'));
    }

    public function test_middleware_accepte_la_route_active_et_admin_groupe(): void
    {
        $route = app('router')->getRoutes()->getByName('stock021i.index');
        $request = Request::create('/stock','GET');
        $request->setRouteResolver(static fn() => $route);
        $request->setUserResolver(fn() => $this->administrateur);
        self::assertSame(200, (new VerifierModuleSociete022())->handle($request,
            static fn() => response('OK'))->getStatusCode());
        self::assertNotNull(app('router')->getRoutes()->getByName('modules022.index'));
    }
}
```

### FILE: phpunit.fortitude022.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 022 — Modules et restrictions">
        <file>tests/Unit/ModulesSocietes022UnitTest.php</file>
        <file>tests/Feature/ModulesSocietes022FeatureTest.php</file>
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

