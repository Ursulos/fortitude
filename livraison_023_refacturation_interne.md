# Livraison 023 — Refacturation interne de gestion

Installation : `php apply_patch.php livraison_023_refacturation_interne.md`, puis `php apply_nav_023.php`, `php artisan migrate`.
Voir GUIDE_023_REFACTURATION_INTERNE.md.

### FILE: database/migrations/2026_11_02_023000_create_refacturations_internes_023.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Refacturation interne de gestion entre sociétés du groupe.
 * Source unique : une ligne porte les DEUX côtés (produit interne chez l'émettrice,
 * charge interne chez la bénéficiaire). Aucune facture, aucun client, aucune TVA.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('refacturations_internes_023', static function (Blueprint $t): void {
            $t->id();
            $t->string('reference', 60);
            $t->unsignedTinyInteger('societe_emettrice_id');
            $t->unsignedTinyInteger('societe_beneficiaire_id');
            $t->date('date_refacturation');
            $t->string('categorie', 40);
            $t->string('libelle', 200);
            $t->decimal('montant', 15, 2);
            $t->enum('statut', ['active', 'annulee'])->default('active');
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('annule_par')->nullable();
            $t->dateTime('annule_le')->nullable();
            $t->string('motif_annulation', 200)->nullable();
            $t->timestamps();
            $t->unique('reference', 'uq_023_reference');
            $t->index(['statut', 'date_refacturation'], 'ix_023_periode');
            $t->index(['societe_emettrice_id', 'statut', 'date_refacturation'], 'ix_023_emettrice');
            $t->index(['societe_beneficiaire_id', 'statut', 'date_refacturation'], 'ix_023_beneficiaire');
            $t->foreign('societe_emettrice_id', 'fk_023_emettrice')->references('id')->on('societes');
            $t->foreign('societe_beneficiaire_id', 'fk_023_beneficiaire')->references('id')->on('societes');
            $t->foreign('created_by', 'fk_023_created_by')->references('id')->on('users');
            $t->foreign('annule_par', 'fk_023_annule_par')->references('id')->on('users');
        });
        DB::statement('ALTER TABLE refacturations_internes_023 ADD CONSTRAINT chk_023_societes CHECK (societe_emettrice_id <> societe_beneficiaire_id)');
        DB::statement('ALTER TABLE refacturations_internes_023 ADD CONSTRAINT chk_023_montant CHECK (montant > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('refacturations_internes_023');
    }
};
```

### FILE: app/Support/AccesRefacturation023.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/** La refacturation interne touche deux sociétés : réservée à la direction groupe. */
final class AccesRefacturation023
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

### FILE: app/Services/RefacturationInterne023.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\AccesRefacturation023;
use App\Support\ResultatGestion021H as R;
use Brick\Math\Exception\MathException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Refacturation interne de GESTION (hors facture, hors TVA, hors trésorerie).
 * Une ligne = produit interne chez l'émettrice + charge interne chez la bénéficiaire :
 * l'écart de groupe est nul par construction. Ne modifie ni factures, ni clients, ni 021H.
 */
final class RefacturationInterne023
{
    private const TABLE = 'refacturations_internes_023';

    public const CATEGORIES = [
        'comptabilite' => 'Comptabilité, facturation et recouvrement',
        'rh_juridique' => 'RH, juridique et administratif',
        'apport_affaires' => 'Apport d’affaires et coordination commerciale',
        'supervision' => 'Télésurveillance et vidéosurveillance',
        'intervention' => 'Intervention et sécurité terrain',
        'direction' => 'Frais de direction et de gouvernance',
        'autre' => 'Autre refacturation de gestion',
    ];

    public function creer(User $acteur, array $donnees): int
    {
        abort_unless(AccesRefacturation023::administrer($acteur), 403);
        $emettrice = (int) ($donnees['societe_emettrice_id'] ?? 0);
        $beneficiaire = (int) ($donnees['societe_beneficiaire_id'] ?? 0);
        if ($emettrice === $beneficiaire) {
            throw ValidationException::withMessages(['societe_beneficiaire_id' => 'La société émettrice et la bénéficiaire doivent être différentes.']);
        }
        $categorie = (string) ($donnees['categorie'] ?? '');
        if (! array_key_exists($categorie, self::CATEGORIES)) {
            throw ValidationException::withMessages(['categorie' => 'Catégorie de refacturation inconnue.']);
        }
        try {
            $montant = R::montant((string) ($donnees['montant'] ?? '0'));
        } catch (MathException) {
            throw ValidationException::withMessages(['montant' => 'Montant invalide (2 décimales maximum).']);
        }
        if ($montant->isLessThanOrEqualTo(0)) {
            throw ValidationException::withMessages(['montant' => 'Le montant doit être strictement positif.']);
        }
        $date = (string) ($donnees['date_refacturation'] ?? '');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw ValidationException::withMessages(['date_refacturation' => 'Date invalide (AAAA-MM-JJ).']);
        }

        return DB::transaction(function () use ($acteur, $emettrice, $beneficiaire, $categorie, $montant, $date, $donnees): int {
            $actives = DB::table('societes')->whereIn('id', [$emettrice, $beneficiaire])
                ->where('actif', 1)->lockForUpdate()->pluck('id')->all();
            if (count($actives) !== 2) {
                throw ValidationException::withMessages(['societe_emettrice_id' => 'Les deux sociétés doivent exister et être actives.']);
            }
            $id = (int) DB::table(self::TABLE)->insertGetId([
                'reference' => 'TMP-'.bin2hex(random_bytes(8)),
                'societe_emettrice_id' => $emettrice, 'societe_beneficiaire_id' => $beneficiaire,
                'date_refacturation' => $date, 'categorie' => $categorie,
                'libelle' => trim((string) $donnees['libelle']),
                'montant' => (string) $montant, 'created_by' => $acteur->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $reference = sprintf('RI-%s-%05d', substr($date, 0, 4), $id);
            DB::table(self::TABLE)->where('id', $id)->update(['reference' => $reference]);
            $this->auditer($acteur, $id, 'create', $emettrice, $beneficiaire, null, [
                'reference' => $reference, 'emettrice' => $emettrice, 'beneficiaire' => $beneficiaire,
                'montant' => (string) $montant, 'categorie' => $categorie, 'date' => $date,
            ]);
            return $id;
        });
    }

    public function annuler(User $acteur, int $id, string $motif): void
    {
        abort_unless(AccesRefacturation023::administrer($acteur), 403);
        $motif = trim($motif);
        if (mb_strlen($motif) < 5) {
            throw ValidationException::withMessages(['motif' => 'Motif d’annulation obligatoire (5 caractères minimum).']);
        }
        DB::transaction(function () use ($acteur, $id, $motif): void {
            $ligne = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            abort_if($ligne === null || $ligne->statut !== 'active', 404);
            DB::table(self::TABLE)->where('id', $id)->update([
                'statut' => 'annulee', 'annule_par' => $acteur->id, 'annule_le' => now(),
                'motif_annulation' => mb_substr($motif, 0, 200), 'updated_at' => now(),
            ]);
            $this->auditer($acteur, $id, 'update', (int) $ligne->societe_emettrice_id,
                (int) $ligne->societe_beneficiaire_id,
                ['statut' => 'active'], ['statut' => 'annulee', 'motif' => mb_substr($motif, 0, 200)]);
        });
    }

    /** Synthèse annuelle par société et pour le groupe (refacturations actives uniquement). */
    public function synthese(int $annee): array
    {
        $du = sprintf('%04d-01-01', $annee);
        $au = sprintf('%04d-12-31', $annee);
        $base = static fn () => DB::table(self::TABLE)->where('statut', 'active')
            ->whereBetween('date_refacturation', [$du, $au]);
        $emis = $base()->groupBy('societe_emettrice_id')
            ->selectRaw('societe_emettrice_id AS id, SUM(montant) AS total')->pluck('total', 'id');
        $recus = $base()->groupBy('societe_beneficiaire_id')
            ->selectRaw('societe_beneficiaire_id AS id, SUM(montant) AS total')->pluck('total', 'id');
        $matrice = $base()->groupBy('societe_emettrice_id', 'societe_beneficiaire_id')
            ->selectRaw('societe_emettrice_id AS emettrice, societe_beneficiaire_id AS beneficiaire, SUM(montant) AS total, COUNT(*) AS nombre')
            ->get()->map(static fn (object $r): array => [
                'emettrice' => (int) $r->emettrice, 'beneficiaire' => (int) $r->beneficiaire,
                'total' => (string) R::montant((string) $r->total), 'nombre' => (int) $r->nombre,
            ])->all();

        $resultats = new CompteResultat021H();
        $lignes = [];
        $tot = ['emis' => '0.00', 'recu' => '0.00', 'avant' => '0.00', 'apres' => '0.00'];
        $societes = DB::table('societes')->orderBy('nom')->get(['id', 'code', 'nom', 'actif']);
        foreach ($societes as $s) {
            $id = (int) $s->id;
            $e = R::montant((string) ($emis[$id] ?? '0'));
            $r = R::montant((string) ($recus[$id] ?? '0'));
            if (! $s->actif && $e->isZero() && $r->isZero()) {
                continue;
            }
            $t = $resultats->lire($id, $annee)['total'];
            $avant = R::indicateur($t['ventes'], $t['autres'], $t['reductions'], $t['charges']);
            $apres = R::indicateur($t['ventes'], (string) R::montant($t['autres'])->plus($e),
                $t['reductions'], (string) R::montant($t['charges'])->plus($r));
            $lignes[] = [
                'id' => $id, 'code' => $s->code, 'nom' => $s->nom,
                'emis' => (string) $e, 'recu' => (string) $r,
                'solde' => (string) $e->minus($r)->toScale(2),
                'avant' => $avant, 'apres' => $apres,
            ];
            $tot['emis'] = (string) R::montant($tot['emis'])->plus($e);
            $tot['recu'] = (string) R::montant($tot['recu'])->plus($r);
            $tot['avant'] = (string) R::montant($tot['avant'])->plus($avant);
            $tot['apres'] = (string) R::montant($tot['apres'])->plus($apres);
        }
        $tot['ecart'] = (string) R::montant($tot['emis'])->minus($tot['recu'])->toScale(2);
        return ['lignes' => $lignes, 'groupe' => $tot, 'matrice' => $matrice];
    }

    public function liste(int $annee, int $limite = 200): array
    {
        return DB::table(self::TABLE.' as r')
            ->join('societes as e', 'e.id', '=', 'r.societe_emettrice_id')
            ->join('societes as b', 'b.id', '=', 'r.societe_beneficiaire_id')
            ->whereBetween('r.date_refacturation', [sprintf('%04d-01-01', $annee), sprintf('%04d-12-31', $annee)])
            ->orderByDesc('r.date_refacturation')->orderByDesc('r.id')->limit($limite)
            ->get(['r.id', 'r.reference', 'r.date_refacturation', 'r.categorie', 'r.libelle', 'r.montant',
                'r.statut', 'r.motif_annulation', 'e.nom as emettrice', 'b.nom as beneficiaire'])->all();
    }

    private function auditer(User $acteur, int $id, string $action, int $emettrice, int $beneficiaire, ?array $avant, array $apres): void
    {
        foreach ([$emettrice, $beneficiaire] as $societe) {
            DB::table('audit_log')->insert([
                'societe_id' => $societe, 'user_id' => $acteur->id, 'table_name' => self::TABLE,
                'row_id' => $id, 'action' => $action,
                'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
                'apres' => json_encode($apres, JSON_THROW_ON_ERROR),
            ]);
        }
    }
}
```

### FILE: app/Http/Requests/CreerRefacturationInterne023Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\RefacturationInterne023;
use App\Support\AccesRefacturation023;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreerRefacturationInterne023Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRefacturation023::administrer($this->user());
    }

    public function rules(): array
    {
        return [
            'societe_emettrice_id' => ['required', 'integer', Rule::exists('societes', 'id')],
            'societe_beneficiaire_id' => ['required', 'integer', 'different:societe_emettrice_id', Rule::exists('societes', 'id')],
            'date_refacturation' => ['required', 'date_format:Y-m-d'],
            'categorie' => ['required', Rule::in(array_keys(RefacturationInterne023::CATEGORIES))],
            'libelle' => ['required', 'string', 'min:3', 'max:200'],
            'montant' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'societe_beneficiaire_id.different' => 'La société émettrice et la bénéficiaire doivent être différentes.',
            'montant.regex' => 'Montant hors taxe positif, avec un point décimal et 2 décimales maximum.',
        ];
    }
}
```

### FILE: app/Http/Requests/AnnulerRefacturationInterne023Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesRefacturation023;
use Illuminate\Foundation\Http\FormRequest;

final class AnnulerRefacturationInterne023Request extends FormRequest
{
    public function authorize(): bool
    {
        return AccesRefacturation023::administrer($this->user());
    }

    public function rules(): array
    {
        return ['motif' => ['required', 'string', 'min:5', 'max:200']];
    }
}
```

### FILE: app/Http/Controllers/RefacturationInterne023Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AnnulerRefacturationInterne023Request;
use App\Http\Requests\CreerRefacturationInterne023Request;
use App\Services\RefacturationInterne023;
use App\Support\AccesRefacturation023;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class RefacturationInterne023Controller extends Controller
{
    public function index(Request $request, RefacturationInterne023 $service): View
    {
        abort_unless(AccesRefacturation023::consulter($request->user()), 403);
        $request->validate(['annee' => ['nullable', 'integer', 'between:2000,2100']]);
        $annee = $request->integer('annee', (int) date('Y'));
        return view('refact023.index', [
            'annee' => $annee,
            'synthese' => $service->synthese($annee),
            'lignes' => $service->liste($annee),
            'societes' => DB::table('societes')->where('actif', 1)->orderBy('nom')->get(['id', 'code', 'nom']),
            'categories' => RefacturationInterne023::CATEGORIES,
            'peutEcrire' => AccesRefacturation023::administrer($request->user()),
        ]);
    }

    public function store(CreerRefacturationInterne023Request $request, RefacturationInterne023 $service): RedirectResponse
    {
        $donnees = $request->validated();
        $service->creer($request->user(), $donnees);
        return redirect()->route('refact023.index', ['annee' => substr($donnees['date_refacturation'], 0, 4)])
            ->with('succes', 'Refacturation interne enregistrée.');
    }

    public function annuler(AnnulerRefacturationInterne023Request $request, int $refacturation, RefacturationInterne023 $service): RedirectResponse
    {
        $service->annuler($request->user(), $refacturation, (string) $request->validated('motif'));
        return redirect()->route('refact023.index', ['annee' => $request->integer('annee', (int) date('Y'))])
            ->with('succes', 'Refacturation interne annulée.');
    }
}
```

### FILE: routes/refacturation023.php | MODE: create
```php
<?php
declare(strict_types=1);

use App\Http\Controllers\RefacturationInterne023Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:30,1'])
    ->prefix('groupe/refacturations')->name('refact023.')->group(function (): void {
        Route::get('/', [RefacturationInterne023Controller::class, 'index'])->name('index');
        Route::post('/', [RefacturationInterne023Controller::class, 'store'])->name('store');
        Route::patch('/{refacturation}/annuler', [RefacturationInterne023Controller::class, 'annuler'])
            ->whereNumber('refacturation')->name('annuler');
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
            Route::middleware('web')->group(base_path('routes/refacturation023.php'));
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

### FILE: resources/views/refact023/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('title', 'Refacturation interne de gestion')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude023.css') }}">
<main class="r23-page">
    <h1>Refacturation interne de gestion</h1>
    <p class="r23-note">Refacturation de gestion entre sociétés du groupe : ce n’est ni une facture, ni un flux bancaire, ni de la TVA. Elle ne modifie ni les clients, ni les factures, ni le chiffre d’affaires externe. Chaque ligne crée un produit interne chez l’émettrice et une charge interne chez la bénéficiaire ; l’écart de groupe est donc nul. L’indicateur reste un indicateur de gestion, non un résultat certifié.</p>
    @if(session('succes'))<p role="status" class="r23-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="r23-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="r23-panel">
        <form method="GET" action="{{ route('refact023.index') }}" class="r23-inline">
            <label for="r23-annee">Année</label>
            <input id="r23-annee" type="number" name="annee" min="2000" max="2100" value="{{ $annee }}" required>
            <button type="submit">Afficher</button>
        </form>
    </section>

    <section class="r23-panel">
        <h2>Synthèse {{ $annee }} par société</h2>
        <div class="r23-scroll"><table class="r23-table">
            <thead><tr><th>Société</th><th>Produits internes (émis)</th><th>Charges internes (reçues)</th><th>Solde</th><th>Indicateur avant</th><th>Indicateur après</th></tr></thead>
            <tbody>
            @forelse($synthese['lignes'] as $l)
                <tr><td>{{ $l['nom'] }} ({{ $l['code'] }})</td>
                    <td>{{ \App\Support\Montant::afficher($l['emis']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['recu']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['solde']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['avant']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['apres']) }}</td></tr>
            @empty
                <tr><td colspan="6">Aucune société.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th>Groupe</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['emis']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['recu']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['ecart']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['avant']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['apres']) }}</th></tr></tfoot>
        </table></div>
        <p class="r23-note">Contrôle : au niveau groupe, l’écart émis/reçu et la différence entre les indicateurs avant et après doivent être nuls.</p>
    </section>

    @if($peutEcrire)
    <section class="r23-panel">
        <h2>Nouvelle refacturation</h2>
        <form method="POST" action="{{ route('refact023.store') }}" class="r23-form">
            @csrf
            <label>Société émettrice
                <select name="societe_emettrice_id" required>
                    <option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_emettrice_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Société bénéficiaire
                <select name="societe_beneficiaire_id" required>
                    <option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_beneficiaire_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Date<input type="date" name="date_refacturation" value="{{ old('date_refacturation', now()->toDateString()) }}" required></label>
            <label>Catégorie
                <select name="categorie" required>
                    @foreach($categories as $code => $libelle)<option value="{{ $code }}" @selected(old('categorie') === $code)>{{ $libelle }}</option>@endforeach
                </select></label>
            <label>Montant HT (MGA)<input type="text" inputmode="decimal" name="montant" value="{{ old('montant') }}" placeholder="150000.00" required></label>
            <label class="r23-wide">Libellé<input type="text" name="libelle" maxlength="200" value="{{ old('libelle') }}" required></label>
            <button type="submit">Enregistrer</button>
        </form>
    </section>
    @endif

    <section class="r23-panel">
        <h2>Détail {{ $annee }}</h2>
        <div class="r23-scroll"><table class="r23-table">
            <thead><tr><th>Référence</th><th>Date</th><th>Émettrice</th><th>Bénéficiaire</th><th>Catégorie</th><th>Libellé</th><th>Montant</th><th>Statut</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($lignes as $r)
                <tr class="{{ $r->statut === 'annulee' ? 'r23-annulee' : '' }}">
                    <td>{{ $r->reference }}</td><td>{{ $r->date_refacturation }}</td>
                    <td>{{ $r->emettrice }}</td><td>{{ $r->beneficiaire }}</td>
                    <td>{{ $categories[$r->categorie] ?? $r->categorie }}</td><td>{{ $r->libelle }}</td>
                    <td>{{ \App\Support\Montant::afficher($r->montant) }}</td>
                    <td>{{ $r->statut === 'active' ? 'Active' : 'Annulée' }}@if($r->motif_annulation)<br><small>{{ $r->motif_annulation }}</small>@endif</td>
                    @if($peutEcrire)
                    <td>@if($r->statut === 'active')
                        <form method="POST" action="{{ route('refact023.annuler', $r->id) }}" class="r23-inline">
                            @csrf @method('PATCH')
                            <input type="hidden" name="annee" value="{{ $annee }}">
                            <input type="text" name="motif" minlength="5" maxlength="200" placeholder="Motif d’annulation" aria-label="Motif d’annulation de {{ $r->reference }}" required>
                            <button type="submit">Annuler</button>
                        </form>@endif</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 9 : 8 }}">Aucune refacturation interne sur cette année.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
```

### FILE: public/css/fortitude023.css | MODE: create
```css
/* Refacturation interne de gestion. */
.r23-page{max-width:1250px;margin:auto;padding:25px 20px 60px;color:#253346}
.r23-page h1{font-size:1.65rem;margin:0 0 8px;font-weight:760}
.r23-note{color:#59687b;font-size:.91rem;line-height:1.55}
.r23-ok{background:#e8f5ec;border:1px solid #b9dcc4;border-radius:7px;padding:10px 13px}
.r23-err{background:#fdecec;border:1px solid #f0bcbc;border-radius:7px;padding:8px 13px}
.r23-err p{margin:4px 0}
.r23-panel{background:#fff;border:1px solid #dde2e7;border-radius:9px;padding:18px;margin-top:17px}
.r23-inline{display:flex;gap:9px;align-items:center;flex-wrap:wrap}
.r23-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;align-items:end}
.r23-form label{display:flex;flex-direction:column;gap:5px;font-size:.88rem;font-weight:600}
.r23-wide{grid-column:1/-1}
.r23-page input,.r23-page select{border:1px solid #ccd5dc;border-radius:6px;padding:8px;background:#fff;color:#253346;max-width:100%}
.r23-page button{border:1px solid #233852;background:#243e61;color:#fff;border-radius:6px;padding:8px 12px;cursor:pointer}
.r23-scroll{overflow-x:auto}
.r23-table{width:100%;border-collapse:collapse;margin-top:12px;font-size:.9rem}
.r23-table td,.r23-table th{border-bottom:1px solid #e9ecef;padding:10px;text-align:left}
.r23-table th{color:#607083;font-size:.78rem;text-transform:uppercase;letter-spacing:.025em}
.r23-table tfoot th{color:#253346;font-size:.9rem;border-top:2px solid #cfd6dd}
.r23-annulee{opacity:.55;text-decoration:line-through}
.r23-annulee td:last-child,.r23-annulee td:nth-child(8){text-decoration:none}
@media(max-width:720px){.r23-page{padding:16px 10px}}
```

### FILE: apply_nav_023.php | MODE: create
```php
<?php
declare(strict_types=1);
// Ajoute le lien « Refacturation interne » dans le menu Holding. Idempotent, avec sauvegarde.
$fichier = __DIR__.'/resources/views/layouts/navigation019.blade.php';
if (! is_file($fichier)) { fwrite(STDERR, "Menu introuvable : $fichier\n"); exit(1); }
$contenu = (string) file_get_contents($fichier);
if (str_contains($contenu, 'refact023.index')) { echo "Menu déjà à jour.\n"; exit(0); }
$ancre = "route('groupe017.index')";
$lignes = preg_split('/(\r\n|\n)/', $contenu, -1, PREG_SPLIT_DELIM_CAPTURE);
$sortie = []; $insere = false;
for ($i = 0; $i < count($lignes); $i += 2) {
    $ligne = $lignes[$i]; $sep = $lignes[$i + 1] ?? '';
    if (str_contains($ligne, "routeIs('holding.*', 'groupe017.*', 'direction021l.groupe')")) {
        $ligne = str_replace("'direction021l.groupe')", "'direction021l.groupe', 'refact023.*')", $ligne);
    }
    $sortie[] = $ligne.$sep;
    if (! $insere && str_contains($ligne, $ancre)) {
        $sortie[] = "            @if(\\App\\Support\\AccesRefacturation023::consulter(auth()->user()))".($sep ?: "\n");
        $sortie[] = "                <a href=\"{{ route('refact023.index') }}\" @if(request()->routeIs('refact023.*')) aria-current=\"page\" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Refacturation interne</span></a>".($sep ?: "\n");
        $sortie[] = "            @endif".($sep ?: "\n");
        $insere = true;
    }
}
if (! $insere) { fwrite(STDERR, "Ancre du menu introuvable : aucune modification.\n"); exit(1); }
$dir = __DIR__.'/.fortitude_backups/nav023_'.date('Ymd_His');
if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) { fwrite(STDERR, "Sauvegarde impossible.\n"); exit(1); }
copy($fichier, $dir.'/navigation019.blade.php');
file_put_contents($fichier, implode('', $sortie));
echo "Menu mis à jour. Sauvegarde : $dir\n";
```

### FILE: tests/Unit/RefacturationInterne023UnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RefacturationInterne023;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

final class RefacturationInterne023UnitTest extends TestCase
{
    public function test_categories_non_vides_et_libelles_texte(): void
    {
        self::assertNotEmpty(RefacturationInterne023::CATEGORIES);
        foreach (RefacturationInterne023::CATEGORIES as $code => $libelle) {
            self::assertMatchesRegularExpression('/^[a-z_]{3,40}$/', $code);
            self::assertNotSame('', trim($libelle));
        }
    }

    public function test_vue_blade_compile_en_php_valide(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/refact023/index.blade.php');
        $php = Blade::compileString($source);
        self::assertNotSame([], token_get_all($php, TOKEN_PARSE));
    }

    public function test_vue_nutilise_aucune_sortie_non_echappee(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/refact023/index.blade.php');
        self::assertStringNotContainsString('{!!', $source);
    }

    public function test_script_menu_est_idempotent_et_ne_touche_pas_au_reste(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/apply_nav_023.php');
        self::assertStringContainsString("str_contains(\$contenu, 'refact023.index')", $source);
        self::assertStringContainsString('.fortitude_backups', $source);
    }
}
```

### FILE: tests/Feature/RefacturationInterne023FeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Requests\CreerRefacturationInterne023Request;
use App\Models\User;
use App\Services\CompteResultat021H;
use App\Services\RefacturationInterne023;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class RefacturationInterne023FeatureTest extends TestCase
{
    private const ANNEE = 2098; // année isolée : aucune autre donnée de test ne s'y trouve.

    private int $a;
    private int $b;
    private User $admin;
    private User $lecteur;
    private User $local;
    private RefacturationInterne023 $service;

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
            throw new \LogicException('ARRÊT : la suite 023 exige fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes', 'users', 'audit_log', 'ecritures_resultat_021h', 'refacturations_internes_023'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new \LogicException('Migration manquante dans fortitude_test : '.$table);
            }
        }
        DB::beginTransaction();
        $ids = [];
        for ($i = 254; $i >= 201 && count($ids) < 2; $i--) {
            if (! DB::table('societes')->where('id', $i)->exists()) {
                DB::table('societes')->insert(['id' => $i, 'code' => 'T023'.$i, 'nom' => 'Société de test 023 '.$i, 'actif' => 1]);
                $ids[] = $i;
            }
        }
        if (count($ids) !== 2) {
            throw new \LogicException('Deux identifiants temporaires sont nécessaires pour 023.');
        }
        [$this->a, $this->b] = $ids;
        $this->admin = $this->utilisateur('complet');
        $this->lecteur = $this->utilisateur('lecture');
        $this->local = $this->utilisateur('aucun');
        $this->service = app(RefacturationInterne023::class);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function utilisateur(string $groupe): User
    {
        $id = DB::table('users')->insertGetId([
            'nom' => 'Compte de test 023', 'email' => 'test023'.bin2hex(random_bytes(7)).'@example.invalid',
            'password_hash' => password_hash('CompteDeTest023!', PASSWORD_ARGON2ID),
            'acces_groupe' => $groupe, 'actif' => 1,
        ]);
        $u = new User();
        $u->id = (int) $id;
        $u->actif = 1;
        $u->acces_groupe = $groupe;
        return $u;
    }

    private function donnees(int $de, int $vers, string $montant, string $date = self::ANNEE.'-03-15'): array
    {
        return ['societe_emettrice_id' => $de, 'societe_beneficiaire_id' => $vers,
            'date_refacturation' => $date, 'categorie' => 'comptabilite',
            'libelle' => 'Tenue comptable mars', 'montant' => $montant];
    }

    private function ligne(array $synthese, int $societe): array
    {
        foreach ($synthese['lignes'] as $l) {
            if ($l['id'] === $societe) {
                return $l;
            }
        }
        self::fail('Société absente de la synthèse : '.$societe);
    }

    public function test_creation_genere_reference_et_audit_dans_les_deux_societes(): void
    {
        $id = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '150000.50'));
        $ligne = DB::table('refacturations_internes_023')->where('id', $id)->first();
        self::assertSame(sprintf('RI-%d-%05d', self::ANNEE, $id), $ligne->reference);
        self::assertSame('150000.50', $ligne->montant);
        self::assertSame('active', $ligne->statut);
        foreach ([$this->a, $this->b] as $societe) {
            self::assertSame(1, DB::table('audit_log')->where('societe_id', $societe)
                ->where('table_name', 'refacturations_internes_023')->where('row_id', $id)
                ->where('action', 'create')->count());
        }
    }

    public function test_refus_des_donnees_incoherentes(): void
    {
        $cas = [
            'même société' => [$this->donnees($this->a, $this->a, '10.00'), 'societe_beneficiaire_id'],
            'montant nul' => [$this->donnees($this->a, $this->b, '0.00'), 'montant'],
            'montant négatif' => [$this->donnees($this->a, $this->b, '-5.00'), 'montant'],
            'trois décimales' => [$this->donnees($this->a, $this->b, '10.005'), 'montant'],
            'date invalide' => [$this->donnees($this->a, $this->b, '10.00', self::ANNEE.'-02-31'), 'date_refacturation'],
            'société inconnue' => [$this->donnees($this->a, 253 === $this->b || 253 === $this->a ? 252 : 253, '10.00'), 'societe_emettrice_id'],
        ];
        $cas['catégorie inconnue'] = [array_merge($this->donnees($this->a, $this->b, '10.00'), ['categorie' => 'x']), 'categorie'];
        foreach ($cas as $nom => [$donnees, $champ]) {
            try {
                $this->service->creer($this->admin, $donnees);
                self::fail('Refus attendu : '.$nom);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($champ, $e->errors(), $nom);
            }
        }
        self::assertSame(0, DB::table('refacturations_internes_023')->count());
    }

    public function test_societe_inactive_refusee(): void
    {
        DB::table('societes')->where('id', $this->b)->update(['actif' => 0]);
        $this->expectException(ValidationException::class);
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '10.00'));
    }

    public function test_seule_la_direction_groupe_complete_ecrit(): void
    {
        foreach ([$this->lecteur, $this->local] as $acteur) {
            try {
                $this->service->creer($acteur, $this->donnees($this->a, $this->b, '10.00'));
                self::fail('403 attendu à la création');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        $id = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '10.00'));
        foreach ([$this->lecteur, $this->local] as $acteur) {
            try {
                $this->service->annuler($acteur, $id, 'Motif suffisant');
                self::fail('403 attendu à l’annulation');
            } catch (HttpException $e) {
                self::assertSame(403, $e->getStatusCode());
            }
        }
        self::assertSame('active', DB::table('refacturations_internes_023')->where('id', $id)->value('statut'));
    }

    public function test_synthese_groupe_est_nette_a_zero(): void
    {
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '1000.00'));
        $this->service->creer($this->admin, $this->donnees($this->b, $this->a, '250.00'));
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '500.25'));
        $s = $this->service->synthese(self::ANNEE);
        $la = $this->ligne($s, $this->a);
        $lb = $this->ligne($s, $this->b);
        self::assertSame('1500.25', $la['emis']);
        self::assertSame('250.00', $la['recu']);
        self::assertSame('1250.25', $la['solde']);
        self::assertSame('250.00', $lb['emis']);
        self::assertSame('1500.25', $lb['recu']);
        self::assertSame('-1250.25', $lb['solde']);
        self::assertSame($s['groupe']['emis'], $s['groupe']['recu']);
        self::assertSame('0.00', $s['groupe']['ecart']);
        self::assertSame('1750.25', $s['groupe']['emis']);
        self::assertCount(2, $s['matrice']);
    }

    public function test_indicateur_groupe_inchange_et_societes_ajustees(): void
    {
        DB::table('ecritures_resultat_021h')->insert([
            'societe_id' => $this->a, 'date_comptable' => self::ANNEE.'-01-15', 'reference' => 'T023-CHARGE',
            'type' => 'charge', 'categorie' => 'administratif', 'libelle' => 'Charge de test',
            'montant_ht' => '400.00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '1000.00'));
        $s = $this->service->synthese(self::ANNEE);
        $la = $this->ligne($s, $this->a);
        $lb = $this->ligne($s, $this->b);
        self::assertSame('-400.00', $la['avant']);
        self::assertSame('600.00', $la['apres']);
        self::assertSame('0.00', $lb['avant']);
        self::assertSame('-1000.00', $lb['apres']);
        self::assertSame($s['groupe']['avant'], $s['groupe']['apres']);
        // Le résultat 021H lui-même n'est jamais modifié par la refacturation.
        self::assertSame('-400.00', (new CompteResultat021H())->lire($this->a, self::ANNEE)['total']['indicateur']);
        self::assertSame(0, DB::table('factures')->whereIn('societe_id', [$this->a, $this->b])->count());
    }

    public function test_annulation_retire_de_la_synthese_trace_et_non_rejouable(): void
    {
        $id = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '300.00'));
        $this->service->annuler($this->admin, $id, 'Erreur de saisie du montant');
        $s = $this->service->synthese(self::ANNEE);
        self::assertSame('0.00', $this->ligne($s, $this->a)['emis']);
        self::assertSame('0.00', $s['groupe']['emis']);
        $ligne = DB::table('refacturations_internes_023')->where('id', $id)->first();
        self::assertSame('annulee', $ligne->statut);
        self::assertSame($this->admin->id, (int) $ligne->annule_par);
        foreach ([$this->a, $this->b] as $societe) {
            self::assertSame(1, DB::table('audit_log')->where('societe_id', $societe)
                ->where('row_id', $id)->where('action', 'update')->count());
        }
        try {
            $this->service->annuler($this->admin, $id, 'Deuxième tentative');
            self::fail('404 attendu sur une annulation répétée');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
        try {
            $this->service->annuler($this->admin, 999999999, 'Inexistante ici');
            self::fail('404 attendu');
        } catch (HttpException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
        $this->expectException(ValidationException::class);
        $autre = $this->service->creer($this->admin, $this->donnees($this->a, $this->b, '5.00'));
        $this->service->annuler($this->admin, $autre, 'abc');
    }

    public function test_contraintes_sql_refusent_une_insertion_directe_incoherente(): void
    {
        $base = ['reference' => 'T023-DIRECT-1', 'societe_emettrice_id' => $this->a,
            'societe_beneficiaire_id' => $this->a, 'date_refacturation' => self::ANNEE.'-01-01',
            'categorie' => 'autre', 'libelle' => 'x', 'montant' => '10.00',
            'created_at' => now(), 'updated_at' => now()];
        foreach ([$base, array_merge($base, ['reference' => 'T023-DIRECT-2', 'societe_beneficiaire_id' => $this->b, 'montant' => '0.00'])] as $ligne) {
            try {
                DB::table('refacturations_internes_023')->insert($ligne);
                self::fail('Contrainte CHECK attendue');
            } catch (QueryException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function test_regles_du_formulaire(): void
    {
        $regles = (new CreerRefacturationInterne023Request())->rules();
        $valide = $this->donnees($this->a, $this->b, '1500.50');
        self::assertTrue(Validator::make($valide, $regles)->passes());
        foreach ([['montant' => '1 500'], ['montant' => '12,50'], ['montant' => '-1'], ['montant' => '1.234'],
            ['societe_beneficiaire_id' => $this->a], ['categorie' => 'inconnue'], ['libelle' => 'ab']] as $mauvais) {
            self::assertTrue(Validator::make(array_merge($valide, $mauvais), $regles)->fails(), json_encode($mauvais));
        }
    }

    public function test_routes_protegees_par_la_chaine_de_securite(): void
    {
        foreach (['refact023.index', 'refact023.store', 'refact023.annuler'] as $nom) {
            $route = Route::getRoutes()->getByName($nom);
            self::assertNotNull($route, $nom);
            $middlewares = $route->gatherMiddleware();
            self::assertContains('auth', $middlewares, $nom);
            self::assertContains(VerifierMfaFortitude::class, $middlewares, $nom);
            self::assertContains(LectureGroupeSeulement::class, $middlewares, $nom);
        }
        self::assertSame(['POST'], Route::getRoutes()->getByName('refact023.store')->methods());
        self::assertContains('PATCH', Route::getRoutes()->getByName('refact023.annuler')->methods());
    }

    public function test_page_se_rend_et_echappe_le_contenu(): void
    {
        $donnees = $this->donnees($this->a, $this->b, '42.00');
        $donnees['libelle'] = '<script>alert(1)</script>';
        $this->service->creer($this->admin, $donnees);
        $this->actingAs($this->admin);
        session()->put('societe_active_id', $this->a);
        // Hors requête web, le middleware qui partage $errors ne s'exécute pas.
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
        $vue = view('refact023.index', [
            'annee' => self::ANNEE, 'synthese' => $this->service->synthese(self::ANNEE),
            'lignes' => $this->service->liste(self::ANNEE),
            'societes' => DB::table('societes')->where('actif', 1)->get(['id', 'code', 'nom']),
            'categories' => RefacturationInterne023::CATEGORIES, 'peutEcrire' => true,
        ]);
        $html = $vue->render();
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        self::assertStringContainsString('Refacturation interne de gestion', $html);
    }
}
```

### FILE: phpunit.fortitude023.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
    bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 023 — Refacturation interne de gestion">
        <file>tests/Unit/RefacturationInterne023UnitTest.php</file>
        <file>tests/Feature/RefacturationInterne023FeatureTest.php</file>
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

### FILE: GUIDE_023_REFACTURATION_INTERNE.md | MODE: create
````markdown
# Livraison 023 — Refacturation interne de gestion

## Principe
Refacturation de gestion entre sociétés du groupe : une ligne unique porte les deux côtés
(produit interne chez l'émettrice, charge interne chez la bénéficiaire). Ce n'est ni une facture,
ni un client, ni de la TVA, ni un flux bancaire. L'écart de groupe est nul par construction.
Ne PAS saisir ces opérations comme des factures clients : elles gonfleraient le CA externe.

## Droits
- Consultation : accès groupe `lecture` ou `complet`.
- Création et annulation : accès groupe `complet` uniquement (l'opération touche deux sociétés).
- Annulation : motif obligatoire, aucune suppression ; audit écrit dans les deux sociétés.

## Ce que la livraison ne modifie pas
Factures, clients, encaissements, `ecritures_resultat_021h` et la vue Holding restent inchangés.
L'indicateur « avant / après » est calculé à l'affichage à partir du résultat 021H.

## Installation
```cmd
php apply_patch.php livraison_023_refacturation_interne.md
php apply_nav_023.php
php artisan migrate
php artisan optimize:clear
```

## Tests
```cmd
php artisan migrate --env=testing
vendor\bin\phpunit -c phpunit.fortitude023.xml
```

## Recette manuelle
1. Compte accès groupe `complet` : menu Holding et gouvernance > Refacturation interne.
2. Créer A → B 1 000,00 : la référence RI-AAAA-00001 apparaît, A a +1 000 émis, B a 1 000 reçus.
3. Ligne « Groupe » : écart 0,00 et indicateurs avant/après identiques.
4. Annuler avec un motif : la ligne est barrée et sort de la synthèse.
5. Compte accès groupe `lecture` : la page s'affiche, sans formulaire ni bouton d'annulation.
6. Compte sans accès groupe : la page répond 403 et le menu n'affiche pas le lien.
````
