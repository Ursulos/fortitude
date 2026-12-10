# Livraison 021 — Catalogue de produits, services et prestations par société

**Prérequis :** Fortitude 020J-B validée, Laravel 13.38, PHP 8.3.33, MySQL 8.0 sur le port 3307.

**Périmètre :** nouveau catalogue isolé par société active : références uniques par société, services et produits, catégorie, unité, périodicité, prix HT et TVA par référence, statut actif/inactif, recherche, filtres, pagination (15), formulaires repliables, audit en transactions. Aucun tarif fictif importé ; aucune modification des devis, factures, contrats et calculs financiers V2. Aucun automatisme de facturation ou de stock à ce stade.

**Sécurité :** routes sous auth + MFA + lecture groupe, société déterminée uniquement côté serveur, 403 pour écriture lecture groupe, rôles direction/commercial pour modification, vérification société sur chaque lecture, modification et audit, contraintes UNIQUE societe_id + code, CSRF, throttle et validation serveur.

**Attention :** ce patch remplace `routes/web.php` depuis la livraison 020 et `resources/views/layouts/navigation019.blade.php` depuis 020-C. S'il y a des personnalisations manuelles sur ces deux fichiers, fusionner avant d'appliquer. Le script de patch refuse toute création de fichier déjà existant et toute modification d'un fichier manquant.

**Migration OBLIGATOIRE avant ouverture de `/catalogue` :** ne jamais effectuer `migrate:fresh`. Lire le guide pour commencer par la base de test ; ne migrer la base principale qu'après sauvegarde, contrôle et tests réussis.

### FILE: database/migrations/2026_11_01_021000_create_catalogue_references_021.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue_references_021', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('code', 30);
            $table->string('nom', 160);
            $table->string('categorie', 80)->nullable();
            $table->text('description')->nullable();
            $table->enum('nature', ['produit', 'service']);
            $table->enum('frequence', ['ponctuel', 'mensuel', 'trimestriel', 'annuel'])->default('ponctuel');
            $table->enum('unite', ['unite', 'heure', 'jour', 'mois', 'forfait'])->default('unite');
            $table->decimal('prix_ht', 15, 2)->default('0.00');
            $table->decimal('tva_taux', 5, 4)->default('0.2000');
            $table->boolean('actif')->default(true);
            $table->unsignedInteger('created_by');
            $table->unsignedInteger('updated_by')->nullable();
            $table->timestamps();

            $table->unique(['societe_id', 'code'], 'uq_021_societe_code');
            $table->index(['societe_id', 'actif', 'nature'], 'ix_021_societe_filtre');
            $table->foreign('societe_id', 'fk_021_societe')->references('id')->on('societes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue_references_021');
    }
};
```

### FILE: app/Support/AccesCatalogue021.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Autorisations explicites ; une lecture Groupe n'accorde jamais l'écriture. */
final class AccesCatalogue021
{
    public static function voir(User $user): bool
    {
        $societe = SocieteActive::id($user);
        if (in_array($user->acces_groupe, ['lecture', 'complet'], true)) {
            return true;
        }
        return DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', $societe)->exists();
    }

    public static function ecrire(User $user): bool
    {
        $societe = SocieteActive::id($user);
        if ($user->acces_groupe === 'lecture') {
            return false;
        }
        if ($user->acces_groupe === 'complet') {
            return true;
        }
        return DB::table('user_societes')->where('user_id', $user->id)
            ->where('societe_id', $societe)
            ->whereIn('role', ['direction', 'commercial'])->exists();
    }
}
```

### FILE: app/Http/Requests/EnregistrerReference021Request.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesCatalogue021;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class EnregistrerReference021Request extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null && AccesCatalogue021::ecrire($this->user());
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code))]);
        }
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        $reference = $this->route('reference');
        $unicite = Rule::unique('catalogue_references_021', 'code')
            ->where('societe_id', $societe);
        if ($reference !== null && $this->routeIs('catalogue021.update')) {
            $unicite->ignore((int) $reference);
        }
        return [
            'code' => ['required', 'string', 'max:30', 'regex:/\A[A-Z0-9][A-Z0-9._-]*\z/D', $unicite],
            'nom' => ['required', 'string', 'max:160'],
            'categorie' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:2000'],
            'nature' => ['required', Rule::in(['produit', 'service'])],
            'frequence' => ['required', Rule::in(['ponctuel', 'mensuel', 'trimestriel', 'annuel'])],
            'unite' => ['required', Rule::in(['unite', 'heure', 'jour', 'mois', 'forfait'])],
            // Préserver les DECIMAL MySQL : saisie à virgule interdite, max. 2 décimales.
            'prix_ht' => ['required', 'string', 'regex:/\A[0-9]{1,13}(?:\.[0-9]{1,2})?\z/D'],
            // 0.2000 = 20 %. Aucune TVA forcée à 20 % : valeur par référence.
            'tva_taux' => ['required', 'string', 'regex:/\A(?:0(?:\.[0-9]{1,4})?|1(?:\.0{1,4})?)\z/D'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('nature') === 'produit' && $this->input('frequence') !== 'ponctuel') {
                $validator->errors()->add('frequence', 'Un produit doit être facturé ponctuellement dans cette première version.');
            }
        });
    }
}
```

### FILE: app/Http/Controllers/Catalogue021Controller.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\EnregistrerReference021Request;
use App\Support\AccesCatalogue021;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Gestion autonome du catalogue. Aucun lien automatique aux écritures financières V2. */
final class Catalogue021Controller extends Controller
{
    private function societe(Request $request): int
    {
        return SocieteActive::id($request->user());
    }

    public function index(Request $request): View
    {
        abort_unless(AccesCatalogue021::voir($request->user()), 403);
        $societe = $this->societe($request);
        $filtres = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'nature' => ['nullable', Rule::in(['produit', 'service'])],
            'actif' => ['nullable', Rule::in(['0', '1'])],
        ]);
        $q = trim((string) ($filtres['q'] ?? ''));
        $query = DB::table('catalogue_references_021')->where('societe_id', $societe);
        if ($q !== '') {
            $query->where(static function ($filtre) use ($q): void {
                $filtre->where('code', 'like', '%'.$q.'%')->orWhere('nom', 'like', '%'.$q.'%');
            });
        }
        if (isset($filtres['nature'])) {
            $query->where('nature', $filtres['nature']);
        }
        if (isset($filtres['actif']) && $filtres['actif'] !== '') {
            $query->where('actif', (int) $filtres['actif']);
        }
        $references = $query->orderBy('nom')->orderBy('id')->paginate(15)->withQueryString();
        $compteurs = DB::table('catalogue_references_021')->where('societe_id', $societe)
            ->selectRaw('COUNT(*) AS total, SUM(CASE WHEN actif = 1 THEN 1 ELSE 0 END) AS actifs, SUM(CASE WHEN frequence <> ? THEN 1 ELSE 0 END) AS recurrentes', ['ponctuel'])
            ->first();
        $tvaDefaut = (string) (DB::table('societes')->where('id', $societe)->value('tva_taux') ?? '0.0000');
        $peutEcrire = AccesCatalogue021::ecrire($request->user());
        return view('catalogue021.index', compact('references', 'compteurs', 'peutEcrire', 'tvaDefaut', 'filtres'));
    }

    public function store(EnregistrerReference021Request $request): RedirectResponse
    {
        $donnees = $request->validated();
        $societe = $this->societe($request);
        DB::transaction(function () use ($request, $societe, $donnees): void {
            $id = DB::table('catalogue_references_021')->insertGetId(array_merge($donnees, [
                'societe_id' => $societe,
                'actif' => 1,
                'created_by' => (int) $request->user()->id,
                'created_at' => now(), 'updated_at' => now(),
            ]));
            $this->journaliser($request, $societe, $id, 'create', null,
                DB::table('catalogue_references_021')->where('societe_id', $societe)->where('id', $id)->first());
        });
        return redirect()->route('catalogue021.index')->with('succes', 'Référence créée.');
    }

    public function edit(Request $request, int $reference): View
    {
        abort_unless(AccesCatalogue021::voir($request->user()), 403);
        $societe = $this->societe($request);
        $element = DB::table('catalogue_references_021')
            ->where('societe_id', $societe)->where('id', $reference)->first();
        abort_if($element === null, 404);
        $historique = DB::table('audit_log')
            ->where('societe_id', $societe)->where('table_name', 'catalogue_references_021')
            ->where('row_id', $reference)->orderByDesc('id')->limit(15)->get();
        $peutEcrire = AccesCatalogue021::ecrire($request->user());
        return view('catalogue021.edit', compact('element', 'historique', 'peutEcrire'));
    }

    public function update(EnregistrerReference021Request $request, int $reference): RedirectResponse
    {
        $donnees = $request->validated();
        $societe = $this->societe($request);
        DB::transaction(function () use ($reference, $donnees, $societe, $request): void {
            $avant = DB::table('catalogue_references_021')->where('societe_id', $societe)
                ->where('id', $reference)->lockForUpdate()->first();
            abort_if($avant === null, 404);
            DB::table('catalogue_references_021')->where('societe_id', $societe)
                ->where('id', $reference)->update(array_merge($donnees, [
                    'updated_by' => (int) $request->user()->id,
                    'updated_at' => now(),
                ]));
            $apres = DB::table('catalogue_references_021')->where('societe_id', $societe)
                ->where('id', $reference)->first();
            $this->journaliser($request, $societe, $reference, 'update', $avant, $apres);
        });
        return redirect()->route('catalogue021.edit', ['reference' => $reference])
            ->with('succes', 'Référence mise à jour.');
    }

    public function statut(Request $request, int $reference): RedirectResponse
    {
        abort_unless(AccesCatalogue021::ecrire($request->user()), 403);
        $donnees = $request->validate(['actif' => ['required', 'boolean']]);
        $societe = $this->societe($request);
        DB::transaction(function () use ($request, $societe, $reference, $donnees): void {
            $query = DB::table('catalogue_references_021')->where('societe_id', $societe)->where('id', $reference);
            $avant = (clone $query)->lockForUpdate()->first();
            abort_if($avant === null, 404);
            $nouveau = (int) $donnees['actif'];
            if ((int) $avant->actif === $nouveau) {
                return;
            }
            (clone $query)->update(['actif' => $nouveau, 'updated_by' => (int) $request->user()->id, 'updated_at' => now()]);
            $apres = (clone $query)->first();
            $this->journaliser($request, $societe, $reference, 'update', $avant, $apres);
        });
        return redirect()->route('catalogue021.index')->with('succes', 'Statut mis à jour.');
    }

    private function journaliser(Request $request, int $societe, int $reference, string $action,
        ?object $avant, ?object $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe,
            'user_id' => (int) $request->user()->id,
            'table_name' => 'catalogue_references_021',
            'row_id' => $reference,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
```

### FILE: resources/views/catalogue021/styles.blade.php | MODE: create
```php
<style>
/* 021 : cartes sobres et neutres, aucun ruban décoratif */
.catalogue021{--c021-border:#dedbd4;--c021-ink:#263143;--c021-paper:#fffefa;--c021-soft:#f5f2ed}
.catalogue021 .c021-card{background:var(--c021-paper);border:1px solid var(--c021-border);border-radius:10px;padding:20px;margin:0 0 18px;box-shadow:0 1px 5px rgba(35,45,60,.025)}
.catalogue021 .c021-metrics{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;margin:18px 0}
.catalogue021 .c021-metric{background:var(--c021-paper);border:1px solid var(--c021-border);border-radius:9px;padding:16px}
.catalogue021 .c021-metric small{display:block;color:#687180;margin-bottom:7px}
.catalogue021 .c021-metric strong{color:var(--c021-ink);font-size:1.45rem}
.catalogue021 .c021-formgrid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:13px}
.catalogue021 .c021-field{display:flex;flex-direction:column;gap:5px;min-width:0}
.catalogue021 .c021-field label{font-weight:600;font-size:.87rem;color:var(--c021-ink)}
.catalogue021 .c021-field input,.catalogue021 .c021-field select,.catalogue021 .c021-field textarea{width:100%;box-sizing:border-box;min-width:0;border:1px solid #cfd5db;border-radius:6px;background:#fff;padding:10px;color:#263143}
.catalogue021 .c021-wide{grid-column:1/-1}
.catalogue021 .c021-actions{display:flex;align-items:center;flex-wrap:wrap;gap:10px;margin-top:16px}
.catalogue021 .c021-btn{display:inline-block;background:#253348;color:#fff;padding:10px 15px;border:0;border-radius:6px;text-decoration:none;cursor:pointer;font:inherit;font-weight:600}
.catalogue021 .c021-mutedbtn{background:var(--c021-soft);color:#263143;border:1px solid var(--c021-border)}
.catalogue021 .c021-accordion{border:1px solid var(--c021-border);border-radius:9px;background:var(--c021-paper);margin-bottom:18px}
.catalogue021 .c021-accordion summary{cursor:pointer;padding:16px 20px;font-weight:650;list-style:disclosure-closed}
.catalogue021 .c021-accordion[open] summary{border-bottom:1px solid var(--c021-border)}
.catalogue021 .c021-accordion-body{padding:18px 20px}
.catalogue021 .c021-tablewrap{overflow-x:auto}
.catalogue021 .c021-table{width:100%;border-collapse:collapse;min-width:710px}
.catalogue021 .c021-table td,.catalogue021 .c021-table th{padding:12px 11px;text-align:left;border-bottom:1px solid #e8e8e5;vertical-align:middle}
.catalogue021 .c021-table th{color:#596579;font-weight:650;font-size:.85rem;background:#f9f8f5}
.catalogue021 .c021-table tbody tr:hover{background:#f9f8f6}
.catalogue021 .c021-link{font-weight:600;color:#244569;text-decoration:underline;text-underline-offset:2px}
.catalogue021 .c021-pill{display:inline-block;background:#edf3ef;color:#22513a;border-radius:5px;padding:4px 7px;font-size:.79rem}
.catalogue021 .c021-pill.inactive{background:#f0efed;color:#686e77}
.catalogue021 .c021-help{font-size:.84rem;color:#69717b}
.catalogue021 .c021-error{color:#a72b39;font-size:.83rem}
.catalogue021 .c021-pagination{margin-top:16px}
.catalogue021 .c021-history{margin:0;padding-left:20px}
.catalogue021 .c021-history li{margin:0 0 10px}
@media(max-width:900px){.catalogue021 .c021-formgrid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:620px){.catalogue021 .c021-formgrid,.catalogue021 .c021-metrics{grid-template-columns:1fr}}
</style>
```

### FILE: resources/views/catalogue021/form.blade.php | MODE: create
```php
<div class="c021-formgrid">
    <div class="c021-field"><label for="c021-code">Référence *</label>
        <input id="c021-code" name="code" maxlength="30" pattern="[A-Za-z0-9][A-Za-z0-9._-]*" value="{{ old('code', $element->code ?? '') }}" required>
        @error('code')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-nom">Désignation *</label>
        <input id="c021-nom" name="nom" maxlength="160" value="{{ old('nom', $element->nom ?? '') }}" required>
        @error('nom')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-categorie">Catégorie</label>
        <input id="c021-categorie" name="categorie" maxlength="80" value="{{ old('categorie', $element->categorie ?? '') }}">
        @error('categorie')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-nature">Nature *</label>
        <select id="c021-nature" name="nature" required>
            @foreach(['service' => 'Service / prestation', 'produit' => 'Produit'] as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('nature', $element->nature ?? 'service') === $valeur)>{{ $libelle }}</option>
            @endforeach
        </select>
        @error('nature')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-frequence">Facturation prévue *</label>
        <select id="c021-frequence" name="frequence" required>
            @foreach(['ponctuel' => 'Ponctuelle', 'mensuel' => 'Mensuelle', 'trimestriel' => 'Trimestrielle', 'annuel' => 'Annuelle'] as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('frequence', $element->frequence ?? 'ponctuel') === $valeur)>{{ $libelle }}</option>
            @endforeach
        </select>
        @error('frequence')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-unite">Unité *</label>
        <select id="c021-unite" name="unite" required>
            @foreach(['unite' => 'Unité', 'heure' => 'Heure', 'jour' => 'Jour', 'mois' => 'Mois', 'forfait' => 'Forfait'] as $valeur => $libelle)
                <option value="{{ $valeur }}" @selected(old('unite', $element->unite ?? 'forfait') === $valeur)>{{ $libelle }}</option>
            @endforeach
        </select>
        @error('unite')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-prix">Prix unitaire HT (MGA) *</label>
        <input id="c021-prix" name="prix_ht" inputmode="decimal" maxlength="16" placeholder="125000.00" value="{{ old('prix_ht', $element->prix_ht ?? '0.00') }}" required>
        @error('prix_ht')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field"><label for="c021-tva">TVA — taux décimal *</label>
        <input id="c021-tva" name="tva_taux" inputmode="decimal" maxlength="6" value="{{ old('tva_taux', $element->tva_taux ?? $tvaDefaut ?? '0.0000') }}" required>
        <span class="c021-help">Ex. 0.2000 = 20 %. Vérifier le taux applicable.</span>
        @error('tva_taux')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
    <div class="c021-field c021-wide"><label for="c021-description">Description interne</label>
        <textarea id="c021-description" name="description" maxlength="2000" rows="3">{{ old('description', $element->description ?? '') }}</textarea>
        @error('description')<span class="c021-error">{{ $message }}</span>@enderror
    </div>
</div>
<p class="c021-help">Le tarif est indicatif : aucune facture ni échéance n'est créée automatiquement. Un produit est ponctuel dans cette version.</p>
```

### FILE: resources/views/catalogue021/index.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
@include('catalogue021.styles')
<div class="catalogue021">
    <div class="page-heading"><div>
        <h1>Catalogue produits et services</h1>
        <p class="muted">Références propres à la société active · Prix unitaires HT en ariary · Gestion indépendante de la facturation.</p>
    </div></div>
    <div class="c021-metrics" aria-label="Synthèse du catalogue">
        <div class="c021-metric"><small>Références</small><strong>{{ (int) ($compteurs->total ?? 0) }}</strong></div>
        <div class="c021-metric"><small>Actives</small><strong>{{ (int) ($compteurs->actifs ?? 0) }}</strong></div>
        <div class="c021-metric"><small>Récurrentes</small><strong>{{ (int) ($compteurs->recurrentes ?? 0) }}</strong></div>
    </div>
    @if($errors->any())
        <div class="c021-card" role="alert"><strong>Vérifie les données saisies.</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if($peutEcrire)
        <details class="c021-accordion" @if($errors->any()) open @endif>
            <summary>Ajouter une référence au catalogue</summary>
            <div class="c021-accordion-body">
                <form method="post" action="{{ route('catalogue021.store') }}">
                    @csrf
                    @include('catalogue021.form')
                    <div class="c021-actions"><button type="submit" class="c021-btn">Enregistrer la référence</button></div>
                </form>
            </div>
        </details>
    @else
        <p class="c021-help">Consultation seule : votre profil ne permet pas de modifier les tarifs.</p>
    @endif
    <details class="c021-accordion" @if(request()->filled('q') || request()->filled('nature') || request()->has('actif')) open @endif>
        <summary>Recherche et filtres</summary>
        <div class="c021-accordion-body">
            <form method="get" action="{{ route('catalogue021.index') }}" class="c021-formgrid">
                <div class="c021-field"><label for="filtre-q">Référence ou désignation</label>
                    <input id="filtre-q" name="q" maxlength="100" value="{{ $filtres['q'] ?? '' }}"></div>
                <div class="c021-field"><label for="filtre-nature">Nature</label><select id="filtre-nature" name="nature">
                    <option value="">Toutes</option>
                    <option value="service" @selected(($filtres['nature'] ?? '') === 'service')>Services</option>
                    <option value="produit" @selected(($filtres['nature'] ?? '') === 'produit')>Produits</option>
                </select></div>
                <div class="c021-field"><label for="filtre-actif">Statut</label><select id="filtre-actif" name="actif">
                    <option value="">Tous</option>
                    <option value="1" @selected(($filtres['actif'] ?? '') === '1')>Actif</option>
                    <option value="0" @selected(($filtres['actif'] ?? '') === '0')>Inactif</option>
                </select></div>
                <div class="c021-actions c021-wide"><button class="c021-btn" type="submit">Filtrer</button>
                    <a class="c021-btn c021-mutedbtn" href="{{ route('catalogue021.index') }}">Réinitialiser</a></div>
            </form>
        </div>
    </details>
    <section class="c021-card" aria-label="Liste des références">
        <h2>Références de la société</h2>
        <p class="c021-help">Affichage limité à 15 lignes par page. Les références inactives restent consultables.</p>
        <div class="c021-tablewrap"><table class="c021-table">
            <thead><tr><th>Référence</th><th>Désignation</th><th>Nature</th><th>Périodicité</th><th>Prix HT (MGA)</th><th>TVA</th><th>Statut</th><th>Action</th></tr></thead>
            <tbody>
                @forelse($references as $reference)
                    <tr>
                        <td><a class="c021-link" href="{{ route('catalogue021.edit', ['reference' => $reference->id]) }}">{{ $reference->code }}</a></td>
                        <td><strong>{{ $reference->nom }}</strong>@if($reference->categorie)<small class="c021-help" style="display:block">{{ $reference->categorie }}</small>@endif</td>
                        <td>{{ $reference->nature === 'service' ? 'Service' : 'Produit' }}</td>
                        <td>{{ ucfirst($reference->frequence) }}</td>
                        <td>{{ number_format((float) $reference->prix_ht, 2, ',', ' ') }}</td>
                        <td>{{ number_format(((float) $reference->tva_taux) * 100, 2, ',', ' ') }} %</td>
                        <td><span class="c021-pill @unless($reference->actif) inactive @endunless">{{ $reference->actif ? 'Actif' : 'Inactif' }}</span></td>
                        <td>
                            @if($peutEcrire)
                                <form method="post" action="{{ route('catalogue021.statut', ['reference' => $reference->id]) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="actif" value="{{ $reference->actif ? '0' : '1' }}">
                                    <button type="submit" class="c021-btn c021-mutedbtn">{{ $reference->actif ? 'Désactiver' : 'Réactiver' }}</button>
                                </form>
                            @else
                                <a class="c021-link" href="{{ route('catalogue021.edit', ['reference' => $reference->id]) }}">Consulter</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">Aucune référence pour ces critères. Le catalogue de cette société peut être encore vide.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        <div class="c021-pagination">{{ $references->links() }}</div>
    </section>
</div>
@endsection
```

### FILE: resources/views/catalogue021/edit.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
@include('catalogue021.styles')
<div class="catalogue021">
    <div class="page-heading"><div><h1>{{ $element->nom }}</h1>
        <p class="muted">Référence {{ $element->code }} · Société active uniquement</p></div>
        <a href="{{ route('catalogue021.index') }}" class="c021-btn c021-mutedbtn">Retour au catalogue</a>
    </div>
    @if($errors->any())
        <div class="c021-card" role="alert"><strong>Veuillez corriger les erreurs.</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div class="c021-card">
        <p><strong>{{ $element->code }}</strong> — {{ $element->nature === 'service' ? 'Service' : 'Produit' }} · {{ $element->actif ? 'Actif' : 'Inactif' }}</p>
        <p class="c021-help">Prix HT : {{ number_format((float) $element->prix_ht, 2, ',', ' ') }} MGA · TVA {{ number_format((float) $element->tva_taux * 100, 2, ',', ' ') }} %</p>
    </div>
    @if($peutEcrire)
        <details class="c021-accordion" @if($errors->any()) open @endif>
            <summary>Modifier cette référence</summary>
            <div class="c021-accordion-body">
                <form method="post" action="{{ route('catalogue021.update', ['reference' => $element->id]) }}">
                    @csrf @method('PUT')
                    @include('catalogue021.form')
                    <div class="c021-actions"><button type="submit" class="c021-btn">Enregistrer les modifications</button></div>
                </form>
            </div>
        </details>
    @else
        <p class="c021-help">Vous disposez d'un accès en lecture seule.</p>
    @endif
    <details class="c021-accordion">
        <summary>Historique des modifications (15 dernières)</summary>
        <div class="c021-accordion-body">
            @if($historique->isEmpty())<p>Aucune modification enregistrée.</p>
            @else
                <ol class="c021-history">
                    @foreach($historique as $evt)
                        @php($avant = is_string($evt->avant) ? json_decode($evt->avant, true) : (array) ($evt->avant ?? []))
                        @php($apres = is_string($evt->apres) ? json_decode($evt->apres, true) : (array) ($evt->apres ?? []))
                        <li>
                            <strong>{{ $evt->action === 'create' ? 'Création' : 'Modification' }}</strong>
                            <span class="c021-help">· {{ $evt->created_at }} · utilisateur #{{ $evt->user_id }}</span>
                            @if(isset($avant['prix_ht'], $apres['prix_ht']) && $avant['prix_ht'] !== $apres['prix_ht'])
                                <div>Prix HT : {{ $avant['prix_ht'] }} → {{ $apres['prix_ht'] }} MGA</div>
                            @endif
                            @if(isset($avant['tva_taux'], $apres['tva_taux']) && $avant['tva_taux'] !== $apres['tva_taux'])
                                <div>Taux TVA : {{ $avant['tva_taux'] }} → {{ $apres['tva_taux'] }}</div>
                            @endif
                            @if(isset($avant['actif'], $apres['actif']) && $avant['actif'] !== $apres['actif'])
                                <div>Statut : {{ $avant['actif'] ? 'Actif' : 'Inactif' }} → {{ $apres['actif'] ? 'Actif' : 'Inactif' }}</div>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </details>
</div>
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
```php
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
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','fournisseurs.*')) open @endif>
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
            @endcan
        </div>
    </details>
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
    <details class="nav-group-019" @if(request()->routeIs('recouvrement.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wallet'])<span>Recouvrement</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('recouvrement.index') }}" @if(request()->routeIs('recouvrement.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Situation clients</span></a>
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

### FILE: tests/Unit/CatalogueStructure021Test.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class CatalogueStructure021Test extends TestCase
{
    private function lire(string $chemin): string
    {
        $fichier = dirname(__DIR__, 2).'/'.$chemin;
        self::assertFileExists($fichier);
        return (string) file_get_contents($fichier);
    }

    public function test_routes_catalogue_protegees_par_auth_et_mfa(): void
    {
        $code = $this->lire('routes/web.php');
        self::assertStringContainsString("VerifierMfaFortitude::class, LectureGroupeSeulement::class", $code);
        foreach (['catalogue021.index', 'catalogue021.store', 'catalogue021.edit', 'catalogue021.update', 'catalogue021.statut'] as $nom) {
            self::assertStringContainsString("->name('".$nom."')", $code);
        }
    }

    public function test_schema_indexe_par_societe_et_unique_par_societe(): void
    {
        $code = $this->lire('database/migrations/2026_11_01_021000_create_catalogue_references_021.php');
        self::assertStringContainsString("$".'table->unique([\'societe_id\', \'code\']', $code);
        self::assertStringContainsString("$".'table->foreign(\'societe_id\'', $code);
        self::assertStringContainsString("$".'table->decimal(\'prix_ht\', 15, 2)', $code);
        self::assertStringContainsString("$".'table->decimal(\'tva_taux\', 5, 4)', $code);
    }

    public function test_permissions_groupe_lecture_ne_peut_pas_ecrire(): void
    {
        $code = $this->lire('app/Support/AccesCatalogue021.php');
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'', $code);
        self::assertStringContainsString("->where('societe_id', $".'societe)', $code);
        self::assertStringContainsString("['direction', 'commercial']", $code);
    }

    public function test_controller_impose_societe_active_sur_toutes_les_requetes(): void
    {
        $code = $this->lire('app/Http/Controllers/Catalogue021Controller.php');
        self::assertStringContainsString('SocieteActive::id(', $code);
        self::assertGreaterThanOrEqual(7, substr_count($code, "->where('societe_id', $".'societe)'));
        self::assertStringContainsString('lockForUpdate()', $code);
    }

    public function test_pas_de_modification_des_factures_et_audit_transactionnel(): void
    {
        $code = $this->lire('app/Http/Controllers/Catalogue021Controller.php');
        self::assertStringNotContainsString("DB::table('factures')", $code);
        self::assertStringContainsString('DB::transaction(', $code);
        self::assertStringContainsString("DB::table('audit_log')->insert", $code);
    }

    public function test_ux_repliable_et_pagination(): void
    {
        $vue = $this->lire('resources/views/catalogue021/index.blade.php');
        self::assertStringContainsString('<details', $vue);
        self::assertStringContainsString('paginate(15)', $this->lire('app/Http/Controllers/Catalogue021Controller.php'));
        self::assertStringContainsString('Consultation seule', $vue);
    }
}
```

### FILE: tests/Feature/Catalogue021Test.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** Transactions sans RefreshDatabase, écriture autorisée exclusivement sur fortitude_test. */
final class Catalogue021Test extends TestCase
{
    private int $a;
    private int $b;
    private User $direction;
    private User $lecture;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307') {
            throw new LogicException('ARRÊT : tests 021 sur fortitude_test / fortitude_test_user :3307 uniquement.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string) ($reel->compte ?? ''), 'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : base MySQL réelle non conforme.');
        }
        foreach (['societes', 'users', 'user_societes', 'audit_log', 'catalogue_references_021'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Migration ou table absente : '.$table);
            }
        }
        DB::beginTransaction();
        $this->a = (int) DB::table('societes')->insertGetId(['code'=>'CAT021A','nom'=>'Test catalogue A','actif'=>1]);
        $this->b = (int) DB::table('societes')->insertGetId(['code'=>'CAT021B','nom'=>'Test catalogue B','actif'=>1]);
        $this->direction = $this->user('direction021', 'aucun');
        $this->lecture = $this->user('lecture021', 'lecture');
        DB::table('user_societes')->insert(['user_id'=>$this->direction->id,'societe_id'=>$this->a,'role'=>'direction']);
    }

    protected function tearDown(): void
    {
        try {
            while (DB::transactionLevel() > 0) { DB::rollBack(); }
        } finally {
            parent::tearDown();
        }
    }

    private function user(string $nom, string $groupe): User
    {
        $id = (int) DB::table('users')->insertGetId([
            'nom'=>$nom,'email'=>$nom.'@example.test',
            'password_hash'=>password_hash('FortitudeTest021!', PASSWORD_ARGON2ID),
            'acces_groupe'=>$groupe,'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user, int $societe): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id'=>$societe,
            'fortitude_mfa_user_id'=>$user->id,
        ]);
    }

    private function donnees(string $code = 'TEST-021'): array
    {
        return [
            'code'=>$code,'nom'=>'Prestation de test','categorie'=>'Sécurité',
            'nature'=>'service','frequence'=>'mensuel','unite'=>'forfait',
            'prix_ht'=>'125000.00','tva_taux'=>'0.2000','description'=>'Essai',
        ];
    }

    private function inserer(int $societe, string $code = 'C-021'): int
    {
        return (int) DB::table('catalogue_references_021')->insertGetId(array_merge($this->donnees($code), [
            'societe_id'=>$societe,'actif'=>1,'created_by'=>(int)$this->direction->id,
            'created_at'=>now(),'updated_at'=>now(),
        ]));
    }

    public function test_creation_et_journal_dans_societe_active(): void
    {
        $this->connecter($this->direction, $this->a);
        $this->post(route('catalogue021.store'), array_merge($this->donnees(), ['societe_id'=>$this->b]))
            ->assertRedirect(route('catalogue021.index'));
        $element = DB::table('catalogue_references_021')->where('code','TEST-021')->first();
        self::assertNotNull($element);
        self::assertSame($this->a, (int) $element->societe_id);
        self::assertSame('125000.00', $element->prix_ht);
        self::assertSame(1, DB::table('audit_log')->where('table_name','catalogue_references_021')
            ->where('row_id',$element->id)->where('action','create')->count());
    }

    public function test_lecture_groupe_autorisee_sans_edition(): void
    {
        $this->inserer($this->a);
        $this->connecter($this->lecture, $this->a);
        $this->get(route('catalogue021.index'))->assertOk()->assertSee('Consultation seule');
        $this->post(route('catalogue021.store'), $this->donnees())->assertForbidden();
        $this->patch(route('catalogue021.statut', ['reference'=>1]), ['actif'=>'0'])->assertForbidden();
    }

    public function test_isolation_de_la_liste_et_de_la_fiche(): void
    {
        $this->inserer($this->a, 'VISIBLE');
        $etranger = $this->inserer($this->b, 'SECRET021');
        $this->connecter($this->direction, $this->a);
        $this->get(route('catalogue021.index'))->assertOk()->assertSee('VISIBLE')->assertDontSee('SECRET021');
        $this->get(route('catalogue021.edit', ['reference'=>$etranger]))->assertNotFound();
        $this->put(route('catalogue021.update', ['reference'=>$etranger]), $this->donnees('AUTRE'))->assertNotFound();
        $this->patch(route('catalogue021.statut', ['reference'=>$etranger]), ['actif'=>'0'])->assertNotFound();
    }

    public function test_codes_identiques_possible_entre_societes_et_interdits_en_local(): void
    {
        $this->inserer($this->b, 'COMMUN');
        $this->connecter($this->direction, $this->a);
        $this->post(route('catalogue021.store'), $this->donnees('COMMUN'))->assertRedirect(route('catalogue021.index'));
        $this->post(route('catalogue021.store'), $this->donnees('COMMUN'))->assertSessionHasErrors('code');
    }

    public function test_validation_prix_tva_et_produit_recurrent(): void
    {
        $this->connecter($this->direction, $this->a);
        $this->post(route('catalogue021.store'), array_merge($this->donnees(), ['prix_ht'=>'-12','tva_taux'=>'1.2']))
            ->assertSessionHasErrors(['prix_ht', 'tva_taux']);
        $this->post(route('catalogue021.store'), array_merge($this->donnees(), ['nature'=>'produit']))
            ->assertSessionHasErrors('frequence');
    }

    public function test_modification_et_desactivation_sont_auditees(): void
    {
        $id = $this->inserer($this->a);
        $this->connecter($this->direction, $this->a);
        $this->put(route('catalogue021.update',['reference'=>$id]), array_merge($this->donnees('C-021'), ['prix_ht'=>'135000.00']))
            ->assertRedirect(route('catalogue021.edit', ['reference'=>$id]));
        $this->patch(route('catalogue021.statut',['reference'=>$id]), ['actif'=>'0'])
            ->assertRedirect(route('catalogue021.index'));
        $element = DB::table('catalogue_references_021')->where('id',$id)->first();
        self::assertSame('135000.00', $element->prix_ht);
        self::assertSame(0, (int) $element->actif);
        self::assertSame(2, DB::table('audit_log')->where('table_name','catalogue_references_021')
            ->where('row_id',$id)->where('action','update')->count());
    }
}
```

### FILE: phpunit.fortitude021.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021 — Catalogue par société">
        <file>tests/Unit/CatalogueStructure021Test.php</file>
        <file>tests/Feature/Catalogue021Test.php</file>
    </testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="APP_DEBUG" value="false" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_HOST" value="127.0.0.1" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
        <env name="CACHE_STORE" value="array" force="true"/>
        <env name="SESSION_DRIVER" value="array" force="true"/>
        <env name="QUEUE_CONNECTION" value="sync" force="true"/>
        <env name="MAIL_MAILER" value="array" force="true"/>
    </php>
</phpunit>
```
