# Livraison 021-F — Décaissements réellement effectués, analyse direction (phase 1)

Prérequis : Fortitude V3 / livraison 021-D validée et migration 016 présente. Ce correctif ajoute un journal de sorties effectivement payées, distinct des prévisions 016 et des écritures fournisseur V2. Il compare des sorties manuellement enregistrées aux encaissements V2 au statut « credite », en séparant reçus non déposés et déposés. **La différence est indicative et ne constitue ni un bénéfice net ni un solde bancaire** ; aucune date de valeur bancaire vérifiée n'existe dans V2 et aucun solde d'ouverture n'est inventé.

Sécurité : MFA et vérification de lecture groupe hérités, autorisations `AccesTresorerie`, `societe_id` présent dans chaque requête, validations de propriété des comptes et factures fournisseurs, audit et annulation sans suppression, montants `DECIMAL(15,2)`, test strict sur `fortitude_test` uniquement. Les tests n'utilisent pas les données du fichier privé et annulent leurs transactions.

Compatibilité : remplace `routes/web.php` et `resources/views/layouts/navigation019.blade.php` (références 021-C), et crée les autres fichiers. Sauvegardez/fusionnez les modifications locales éventuelles des deux fichiers remplacés. Ne touchez pas aux comptages `montant_paye` fournisseurs V2 ni à `encaissements` : aucune synchronisation automatique n'a été autorisée. Aucune donnée du classeur confidentiel n'est copiée ou transmise.

**Test uniquement d'abord**, puis sauvegarde de `fortitude` et migration ciblée en production après validation.

### FILE: database/migrations/2026_11_01_021600_create_decaissements_021f.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('decaissements_021f', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedTinyInteger('societe_id');
            $table->string('reference', 60);
            $table->date('date_paiement');
            $table->string('beneficiaire', 160);
            $table->string('libelle', 200);
            $table->string('categorie', 32);
            $table->decimal('montant', 15, 2);
            $table->string('mode_paiement', 24);
            $table->unsignedInteger('compte_id')->nullable();
            $table->unsignedBigInteger('fournisseur_facture_id')->nullable();
            $table->string('reference_piece', 100)->nullable();
            $table->text('observations')->nullable();
            $table->enum('statut', ['actif','annule'])->default('actif');
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('annule_par')->nullable();
            $table->dateTime('annule_le')->nullable();
            $table->timestamps();
            $table->unique(['societe_id','reference'], 'uq_021f_decaissement_reference');
            $table->index(['societe_id','statut','date_paiement'], 'ix_021f_decaissement_date');
            $table->index(['societe_id','categorie','date_paiement'], 'ix_021f_decaissement_categorie');
            $table->foreign('societe_id', 'fk_021f_societe')->references('id')->on('societes');
            $table->foreign('compte_id', 'fk_021f_compte')->references('id')->on('comptes');
            $table->foreign('fournisseur_facture_id', 'fk_021f_facture_fournisseur')
                ->references('id')->on('fournisseurs_factures');
            $table->foreign('created_by', 'fk_021f_createur')->references('id')->on('users');
            $table->foreign('annule_par', 'fk_021f_annulateur')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('decaissements_021f');
    }
};
```

### FILE: app/Support/CategoriesDecaissements021F.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

final class CategoriesDecaissements021F
{
    public const LIBELLES = [
        'fournisseur' => 'Paiement fournisseur',
        'salaires' => 'Salaires et rémunérations',
        'social' => 'Charges sociales',
        'fiscalite' => 'Impôts et taxes',
        'loyer' => 'Loyers et locaux',
        'exploitation' => 'Charges d’exploitation',
        'stock' => 'Achats et stocks',
        'investissement' => 'Investissement / immobilisation',
        'autre' => 'Autre décaissement',
    ];

    public const MODES = [
        'virement' => 'Virement', 'cheque' => 'Chèque',
        'especes' => 'Espèces', 'mobile_money' => 'Mobile money',
        'carte' => 'Carte', 'autre' => 'Autre',
    ];
}
```

### FILE: app/Http/Requests/CreerDecaissement021FRequest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\AccesTresorerie;
use App\Support\CategoriesDecaissements021F;
use App\Support\SocieteActive;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class CreerDecaissement021FRequest extends FormRequest
{
    public function authorize(): bool
    {
        return AccesTresorerie::ecrire($this->user());
    }

    public function rules(): array
    {
        $societe = SocieteActive::id($this->user());
        return [
            'reference' => ['required','string','max:60',
                Rule::unique('decaissements_021f', 'reference')->where('societe_id', $societe)],
            'date_paiement' => ['required','date_format:Y-m-d','before_or_equal:'.now()->toDateString()],
            'beneficiaire' => ['required','string','max:160'],
            'libelle' => ['required','string','max:200'],
            'categorie' => ['required', Rule::in(array_keys(CategoriesDecaissements021F::LIBELLES))],
            'montant' => ['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'mode_paiement' => ['required', Rule::in(array_keys(CategoriesDecaissements021F::MODES))],
            'compte_id' => ['nullable','integer',Rule::exists('comptes','id')
                ->where('societe_id',$societe)->where('actif',1)],
            'fournisseur_facture_id' => ['nullable','integer',Rule::exists('fournisseurs_factures','id')
                ->where('societe_id',$societe)],
            'reference_piece' => ['nullable','string','max:100'],
            'observations' => ['nullable','string','max:3000'],
        ];
    }
}
```

### FILE: app/Services/JournalDecaissements021F.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\SocieteActive;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Journal déclaratif de sorties réellement effectuées. N'altère jamais la comptabilité V2. */
final class JournalDecaissements021F
{
    /** @param array<string, mixed> $donnees */
    public function creer(array $donnees): int
    {
        return DB::transaction(function () use ($donnees): int {
            $societe = SocieteActive::id(Auth::user());
            // Les références étrangères sont recontrôlées au niveau serveur, dans la transaction.
            if (! empty($donnees['compte_id']) && ! DB::table('comptes')
                ->where('societe_id',$societe)->where('id',$donnees['compte_id'])
                ->where('actif',1)->exists()) {
                throw ValidationException::withMessages(['compte_id'=>'Compte inaccessible ou inactif.']);
            }
            if (! empty($donnees['fournisseur_facture_id']) && ! DB::table('fournisseurs_factures')
                ->where('societe_id',$societe)->where('id',$donnees['fournisseur_facture_id'])->exists()) {
                throw ValidationException::withMessages(['fournisseur_facture_id'=>'Facture fournisseur inaccessible.']);
            }
            $ligne = array_merge($donnees, [
                'societe_id'=>$societe, 'statut'=>'actif',
                'created_by'=>Auth::id(), 'created_at'=>now(), 'updated_at'=>now(),
            ]);
            $id = (int) DB::table('decaissements_021f')->insertGetId($ligne);
            $this->auditer($societe,$id,'create',null,$ligne);
            return $id;
        });
    }

    public function annuler(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $societe = SocieteActive::id(Auth::user());
            $avant = DB::table('decaissements_021f')->where('societe_id',$societe)
                ->where('id',$id)->lockForUpdate()->first();
            if (! $avant) { abort(404); }
            if ($avant->statut !== 'actif') {
                throw ValidationException::withMessages(['statut'=>'Cette sortie est déjà annulée.']);
            }
            DB::table('decaissements_021f')->where('societe_id',$societe)->where('id',$id)->update([
                'statut'=>'annule','annule_par'=>Auth::id(),
                'annule_le'=>now(),'updated_at'=>now(),
            ]);
            $apres = DB::table('decaissements_021f')->where('societe_id',$societe)
                ->where('id',$id)->first();
            $this->auditer($societe,$id,'update',(array)$avant,(array)$apres);
        });
    }

    private function auditer(int $societe, int $id, string $action, ?array $avant, array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id'=>$societe,'user_id'=>Auth::id(),
            'table_name'=>'decaissements_021f','row_id'=>$id,'action'=>$action,
            'avant'=>$avant === null ? null : json_encode($avant,JSON_THROW_ON_ERROR),
            'apres'=>json_encode($apres,JSON_THROW_ON_ERROR),
        ]);
    }

    /** Calcul DECIMAL sans float, centimes préservés. */
    public static function netIndicatif(string $entrees, string $sorties): string
    {
        return (string) BigDecimal::of($entrees)->minus(BigDecimal::of($sorties))->toScale(2);
    }
}
```

### FILE: app/Services/SyntheseTresorerie021F.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Les recettes V2 sont réparties par statut : seuls les crédits déclarés sont
 * comparés aux dépenses déclarées. Ce net n'est PAS un solde bancaire certifié.
 */
final class SyntheseTresorerie021F
{
    public function lire(int $societe, string $du, string $au): array
    {
        $base = DB::table('decaissements_021f')
            ->where('societe_id',$societe)->where('statut','actif')
            ->whereBetween('date_paiement',[$du,$au]);
        $depenses = (clone $base)->selectRaw('COUNT(*) AS nombre')
            ->selectRaw('COALESCE(SUM(montant),0) AS montant')
            ->selectRaw('COALESCE(SUM(CASE WHEN compte_id IS NULL THEN montant ELSE 0 END),0) AS sans_compte')
            ->first();
        $categories = (clone $base)->select('categorie')
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(montant),0) AS montant')
            ->groupBy('categorie')->orderByDesc('montant')->get();
        $encaissements = DB::table('encaissements')->where('societe_id',$societe)
            ->whereBetween('date_encaissement',[$du,$au])->selectRaw(
                "COALESCE(SUM(CASE WHEN statut = 'credite' THEN montant ELSE 0 END),0) AS credites"
            )->selectRaw(
                "COALESCE(SUM(CASE WHEN statut = 'recu_non_depose' THEN montant ELSE 0 END),0) AS non_deposes"
            )->selectRaw(
                "COALESCE(SUM(CASE WHEN statut = 'depose' THEN montant ELSE 0 END),0) AS deposes"
            )->first();
        $entrees = (string) $encaissements->credites;
        $sorties = (string) $depenses->montant;
        return [
            'entrees_creditees'=>$entrees,
            'encaissements_non_deposes'=>(string)$encaissements->non_deposes,
            'encaissements_deposes'=>(string)$encaissements->deposes,
            'sorties'=>$sorties,
            'nombre_sorties'=>(int)$depenses->nombre,
            'sans_compte'=>(string)$depenses->sans_compte,
            'net_indicatif'=>JournalDecaissements021F::netIndicatif($entrees,$sorties),
            'categories'=>$categories,
        ];
    }
}
```

### FILE: app/Http/Controllers/Decaissements021FController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CreerDecaissement021FRequest;
use App\Services\JournalDecaissements021F;
use App\Services\SyntheseTresorerie021F;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Decaissements021FController extends Controller
{
    public function index(Request $request, SyntheseTresorerie021F $synthese): View
    {
        abort_unless(AccesTresorerie::voir($request->user()),403);
        $filtres = $request->validate([
            'du'=>['nullable','date_format:Y-m-d'],
            'au'=>['nullable','date_format:Y-m-d','after_or_equal:du'],
        ]);
        $du = $filtres['du'] ?? now()->startOfMonth()->toDateString();
        $au = $filtres['au'] ?? now()->toDateString();
        if ($du > $au || CarbonImmutable::parse($du)->diffInDays(CarbonImmutable::parse($au)) > 366) {
            throw ValidationException::withMessages(['periode'=>'Sélectionner une période de 366 jours maximum.']);
        }
        $societe = SocieteActive::id($request->user());
        $rapport = $synthese->lire($societe,$du,$au);
        $lignes = DB::table('decaissements_021f as d')
            ->leftJoin('comptes as c', function ($j): void {
                $j->on('c.id','=','d.compte_id')->on('c.societe_id','=','d.societe_id');
            })
            ->where('d.societe_id',$societe)
            ->whereBetween('d.date_paiement',[$du,$au])
            ->select(['d.id','d.reference','d.date_paiement','d.beneficiaire',
                'd.libelle','d.categorie','d.montant','d.mode_paiement',
                'd.reference_piece','d.fournisseur_facture_id','d.statut','c.libelle AS compte'])
            ->orderByDesc('d.date_paiement')->orderByDesc('d.id')
            ->paginate(15)->withQueryString();
        $comptes = DB::table('comptes')->where('societe_id',$societe)
            ->where('actif',1)->orderBy('libelle')->get(['id','libelle','type']);
        $fournisseurs = DB::table('fournisseurs_factures')->where('societe_id',$societe)
            ->orderByDesc('date_facture')->limit(100)->get(['id','reference','fournisseur']);
        $peutEcrire = AccesTresorerie::ecrire($request->user());
        return view('tresorerie.decaissements021f', compact(
            'du','au','rapport','lignes','comptes','fournisseurs','peutEcrire'
        ));
    }

    public function store(CreerDecaissement021FRequest $request, JournalDecaissements021F $journal): RedirectResponse
    {
        $journal->creer($request->validated());
        return redirect()->route('tresorerie021f.index')->with('succes','Décaissement enregistré.');
    }

    public function annuler(Request $request, int $decaissement, JournalDecaissements021F $journal): RedirectResponse
    {
        abort_unless(AccesTresorerie::ecrire($request->user()),403);
        $journal->annuler($decaissement);
        return redirect()->route('tresorerie021f.index')->with('succes','Décaissement annulé avec traçabilité.');
    }
}
```

### FILE: resources/views/tresorerie/decaissements021f.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021f.css') }}?v=1">
@php
    $montant = static fn ($val) => \App\Support\Montant::afficher((string)$val);
    $categories = \App\Support\CategoriesDecaissements021F::LIBELLES;
    $modes = \App\Support\CategoriesDecaissements021F::MODES;
@endphp
<header class="t021f-head">
    <div><p class="t021f-eye">FINANCE / FLUX CONSTATÉS</p><h1>Décaissements & entrées enregistrées</h1>
        <p>Une vue courte pour la direction, les pièces et les catégories dans les rubriques détaillées.</p></div>
    <a href="{{ route('tresorerie.index') }}">Prévisions 7 / 30 / 90 jours</a>
</header>
<form class="t021f-filters" method="get" action="{{ route('tresorerie021f.index') }}">
    <label>Du <input type="date" name="du" value="{{ $du }}" required></label>
    <label>Au <input type="date" name="au" value="{{ $au }}" required></label>
    <button type="submit">Actualiser</button>
</form>
@if($errors->any())
    <div role="alert" class="t021f-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif
<div class="t021f-kpis">
    <article><span>Entrées déclarées créditées</span><strong>{{ $montant($rapport['entrees_creditees']) }}</strong><small>Encaissements V2 « crédité » datés de la période</small></article>
    <article><span>Décaissements saisis</span><strong>{{ $montant($rapport['sorties']) }}</strong><small>{{ $rapport['nombre_sorties'] }} sortie(s) non annulée(s)</small></article>
    <article><span>Différence indicative</span><strong>{{ $montant($rapport['net_indicatif']) }}</strong><small>Crédités déclarés − sorties saisies</small></article>
    <article><span>Reçus non encore crédités</span><strong>{{ $montant(\Brick\Math\BigDecimal::of($rapport['encaissements_non_deposes'])->plus($rapport['encaissements_deposes'])) }}</strong><small>Reçus non déposés et déposés ; hors différence</small></article>
</div>
<p class="t021f-warning"><strong>Lecture financière :</strong> la différence affichée n'est ni un bénéfice, ni un solde bancaire, ni un résultat comptable. La date d'encaissement V2 peut différer de la date de crédit bancaire. Les sorties sont déclarées, non rapprochées à un relevé. Aucun solde initial bancaire n'est encore enregistré.</p>
<details class="t021f-section">
    <summary><span>Répartition des sorties par catégorie</span><small>Comprendre où part l'argent</small></summary>
    <div class="t021f-body"><div class="t021f-table"><table>
        <thead><tr><th>Catégorie</th><th class="t021f-number">Nombre</th><th class="t021f-number">Montant sorti</th></tr></thead>
        <tbody>@forelse($rapport['categories'] as $ligne)
            <tr><td>{{ $categories[$ligne->categorie] ?? $ligne->categorie }}</td><td class="t021f-number">{{ $ligne->nombre }}</td><td class="t021f-number">{{ $montant($ligne->montant) }}</td></tr>
        @empty<tr><td colspan="3">Aucune sortie enregistrée pour cette période.</td></tr>@endforelse</tbody>
    </table></div></div>
</details>
<details class="t021f-section">
    <summary><span>Journal des décaissements</span><small>Pièces, bénéficiaires, comptes et annulations</small></summary>
    <div class="t021f-body">
        <p class="t021f-note">Les annulations restent dans le journal pour conserver la traçabilité. Les sorties sans compte affecté ne permettent pas encore de reconstituer un solde bancaire.</p>
        <div class="t021f-table"><table>
            <thead><tr><th>Date</th><th>Référence / pièce</th><th>Bénéficiaire et motif</th><th>Catégorie</th><th>Compte / mode</th><th class="t021f-number">Montant</th><th>État</th><th>Action</th></tr></thead>
            <tbody>@forelse($lignes as $ligne)
                <tr><td>{{ \Illuminate\Support\Carbon::parse($ligne->date_paiement)->format('d/m/Y') }}</td>
                    <td>{{ $ligne->reference }}<small>{{ $ligne->reference_piece ?: '—' }}</small></td>
                    <td>{{ $ligne->beneficiaire }}<small>{{ $ligne->libelle }}</small></td>
                    <td>{{ $categories[$ligne->categorie] ?? $ligne->categorie }}</td>
                    <td>{{ $ligne->compte ?: 'Non affecté' }}<small>{{ $modes[$ligne->mode_paiement] ?? $ligne->mode_paiement }}</small></td>
                    <td class="t021f-number">{{ $montant($ligne->montant) }}</td>
                    <td>{{ $ligne->statut === 'actif' ? 'Enregistré' : 'Annulé' }}</td>
                    <td>@if($peutEcrire && $ligne->statut === 'actif')
                        <form action="{{ route('tresorerie021f.annuler', $ligne->id) }}" method="post" onsubmit="return confirm('Annuler cette sortie ? La ligne restera dans le journal.');">@csrf @method('PATCH')<button class="t021f-link" type="submit">Annuler</button></form>
                        @else — @endif</td>
                </tr>
            @empty<tr><td colspan="8">Aucune ligne sur la période sélectionnée.</td></tr>@endforelse</tbody>
        </table></div>
        <div class="t021f-pagination">{{ $lignes->links() }}</div>
    </div>
</details>
@if($peutEcrire)
<details class="t021f-section" @if($errors->any()) open @endif>
    <summary><span>Enregistrer une dépense déjà payée</span><small>Saisie tracée, sans modification des factures V2</small></summary>
    <div class="t021f-body">
        <p class="t021f-note">Saisir uniquement une sortie effectivement réalisée, jamais une prévision. Une facture fournisseur liée reste inchangée : l'imputation comptable sera traitée dans une étape de rapprochement.</p>
        <form class="t021f-form" method="post" action="{{ route('tresorerie021f.store') }}">@csrf
            <label>Référence unique <input required maxlength="60" name="reference" value="{{ old('reference') }}"></label>
            <label>Date du paiement <input required type="date" max="{{ now()->toDateString() }}" name="date_paiement" value="{{ old('date_paiement',now()->toDateString()) }}"></label>
            <label>Bénéficiaire <input required maxlength="160" name="beneficiaire" value="{{ old('beneficiaire') }}"></label>
            <label>Motif <input required maxlength="200" name="libelle" value="{{ old('libelle') }}"></label>
            <label>Montant payé (Ar) <input required type="number" name="montant" step="0.01" min="0.01" value="{{ old('montant') }}"></label>
            <label>Catégorie <select name="categorie" required><option value="">Choisir…</option>@foreach($categories as $code=>$libelle)
                <option value="{{ $code }}" @selected(old('categorie') === $code)>{{ $libelle }}</option>@endforeach</select></label>
            <label>Mode de paiement <select name="mode_paiement" required><option value="">Choisir…</option>@foreach($modes as $code=>$libelle)
                <option value="{{ $code }}" @selected(old('mode_paiement') === $code)>{{ $libelle }}</option>@endforeach</select></label>
            <label>Compte / caisse <select name="compte_id"><option value="">Non affecté</option>@foreach($comptes as $c)
                <option value="{{ $c->id }}" @selected((string)old('compte_id') === (string)$c->id)>{{ $c->libelle }} ({{ $c->type }})</option>@endforeach</select></label>
            <label>Facture fournisseur liée (indicatif seulement) <select name="fournisseur_facture_id"><option value="">Aucune</option>@foreach($fournisseurs as $f)
                <option value="{{ $f->id }}" @selected((string)old('fournisseur_facture_id') === (string)$f->id)>{{ $f->reference }} — {{ $f->fournisseur }}</option>@endforeach</select></label>
            <label>Référence de justificatif <input maxlength="100" name="reference_piece" value="{{ old('reference_piece') }}"></label>
            <label class="t021f-wide">Observation <textarea maxlength="3000" name="observations">{{ old('observations') }}</textarea></label>
            <div class="t021f-wide"><button type="submit">Enregistrer le décaissement</button></div>
        </form>
    </div>
</details>
@endif
<details class="t021f-section">
    <summary><span>Contrôles et limites du suivi</span><small>Comment interpréter les montants</small></summary>
    <div class="t021f-body">
        <p>Sorties sans compte affecté sur cette période : <strong>{{ $montant($rapport['sans_compte']) }}</strong>.</p>
        <p>Encaissements V2 « déposé » mais pas encore « crédité » : <strong>{{ $montant($rapport['encaissements_deposes']) }}</strong>. Reçus non déposés : <strong>{{ $montant($rapport['encaissements_non_deposes']) }}</strong>.</p>
        <p>Les encaissements V2 ne possèdent pas de date de crédit bancaire indépendante : le graphique et la différence utilisent leur date d'encaissement enregistrée. Les décaissements saisis ici ne mettent pas à jour le cumul payé des fournisseurs.</p>
        <p><strong>Prochaine étape :</strong> soldes d'ouverture, rapprochements bancaires et règlements fournisseurs datés ; puis compte de résultat comptable séparé.</p>
    </div>
</details>
@endsection
```

### FILE: public/css/fortitude021f.css | MODE: create
```css
/* Livraison 021-F : cartes sobres, aucun ruban ni pseudo-element decoratif. */
.t021f-head{display:flex;justify-content:space-between;align-items:start;gap:20px;margin-bottom:18px;flex-wrap:wrap}
.t021f-head h1{margin:4px 0;font-size:clamp(22px,2.3vw,30px);letter-spacing:-.025em}
.t021f-head p{margin:4px 0;color:#626a70}.t021f-eye{font-size:11px;letter-spacing:.1em;font-weight:700}
.t021f-head a{font-weight:600;color:#234563;text-decoration:none}.t021f-filters{display:flex;align-items:end;gap:12px;flex-wrap:wrap;margin:14px 0 20px}
.t021f-filters label,.t021f-form label{display:grid;gap:5px;font-size:13px;font-weight:600;color:#343f49}
.t021f-filters input,.t021f-form input,.t021f-form select,.t021f-form textarea{border:1px solid #d8dce0;background:white;border-radius:8px;padding:9px 11px;font:inherit;max-width:100%;color:#263440}
.t021f-filters button,.t021f-form button{background:#24364a;border:0;color:#fff;border-radius:8px;padding:10px 18px;cursor:pointer;font:inherit;font-weight:600}
.t021f-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:12px}
.t021f-kpis article{background:#fffefa;border:1px solid #e2ddd5;border-radius:10px;padding:17px 16px;min-width:0;display:grid;gap:8px}
.t021f-kpis article span{font-size:13px;color:#59636d}.t021f-kpis article strong{font-size:clamp(17px,2vw,24px);color:#273442;font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.t021f-kpis article small{font-size:11px;color:#68717a;line-height:1.4}
.t021f-warning,.t021f-note{font-size:13px;line-height:1.6;color:#5c636b;background:#f7f6f3;padding:12px 15px;border-radius:8px;margin:12px 0 18px}
.t021f-section{background:#fffefa;border:1px solid #e3dfd8;border-radius:10px;margin:12px 0;overflow:hidden}
.t021f-section summary{display:flex;align-items:center;justify-content:space-between;gap:12px;cursor:pointer;list-style:none;padding:16px 18px;font-weight:650;color:#283642}
.t021f-section summary::-webkit-details-marker{display:none}.t021f-section summary:after{content:'⌄';font-size:19px;color:#78818b}.t021f-section[open] summary:after{transform:rotate(180deg)}
.t021f-section summary small{color:#747d84;font-size:12px;font-weight:400}.t021f-body{padding:0 18px 18px}
.t021f-table{overflow-x:auto}.t021f-table table{width:100%;border-collapse:collapse;font-size:13px;min-width:650px}
.t021f-table th,.t021f-table td{padding:11px 9px;text-align:left;border-bottom:1px solid #ece8e2;vertical-align:top}
.t021f-table th{font-weight:650;color:#47535d}.t021f-table td small{display:block;margin-top:4px;color:#77818a}
.t021f-number{text-align:right!important;white-space:nowrap;font-variant-numeric:tabular-nums}
.t021f-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:15px}.t021f-wide{grid-column:1/-1}.t021f-form textarea{min-height:70px}
.t021f-error{border:1px solid #e1bbbb;background:#fff8f8;border-radius:8px;padding:12px;color:#813939}.t021f-link{border:0;background:none;text-decoration:underline;cursor:pointer;color:#8b3c3c;padding:0;font:inherit}
.t021f-pagination{padding:12px 0}.t021f-head a:hover,.t021f-link:hover{text-decoration:underline}
@media(max-width:900px){.t021f-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.t021f-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:550px){.t021f-kpis,.t021f-form{grid-template-columns:1fr}.t021f-section summary{align-items:flex-start;flex-direction:column}.t021f-filters{align-items:stretch}}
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
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','fournisseurs.*')) open @endif>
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

### FILE: tests/Feature/Decaissements021FTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\JournalDecaissements021F;
use App\Services\SyntheseTresorerie021F;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

final class Decaissements021FTest extends TestCase
{
    private int $societeA;
    private int $societeB;
    private User $direction;
    private User $lecture;

    protected function setUp(): void
    {
        parent::setUp();
        $cfg = config('database.connections.mysql');
        if (config('app.env') !== 'testing' || config('database.default') !== 'mysql'
            || ($cfg['database'] ?? '') !== 'fortitude_test'
            || ($cfg['username'] ?? '') !== 'fortitude_test_user'
            || (string) ($cfg['port'] ?? '') !== '3307'
            || ! in_array($cfg['host'] ?? '', ['127.0.0.1','localhost'], true)) {
            throw new LogicException('ARRÊT : tests 021-F sur fortitude_test uniquement.');
        }
        $reel = DB::selectOne('SELECT DATABASE() AS nom, CURRENT_USER() AS compte');
        if (($reel->nom ?? '') !== 'fortitude_test'
            || ! str_starts_with((string)($reel->compte ?? ''),'fortitude_test_user@')) {
            throw new LogicException('ARRÊT : identité SQL de test inattendue.');
        }
        foreach (['societes','user_societes','users','comptes','fournisseurs_factures',
            'encaissements','audit_log','decaissements_021f'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException('Migration absente : '.$table);
            }
        }
        DB::beginTransaction();
        try {
            $utilises = array_fill_keys(DB::table('societes')->pluck('id')->map('intval')->all(), true);
            $libres=[];
            for ($i=254;$i>=1 && count($libres)<2;$i--) {
                if (! isset($utilises[$i])) { $libres[]=$i; }
            }
            if (count($libres)<2) { throw new LogicException('Deux identifiants sociétés de test libres requis.'); }
            [$this->societeA,$this->societeB]=$libres;
            foreach ($libres as $id) {
                DB::table('societes')->insert(['id'=>$id,'code'=>'TF021'.$id,'nom'=>'Fixture 021F '.$id,'actif'=>1]);
            }
            $this->direction=$this->nouvelUtilisateur('direction021f','aucun');
            $this->lecture=$this->nouvelUtilisateur('lecture021f','lecture');
            DB::table('user_societes')->insert([
                'user_id'=>$this->direction->id,'societe_id'=>$this->societeA,'role'=>'direction',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();throw $e;
        }
    }

    protected function tearDown(): void
    {
        try { while(DB::transactionLevel()>0) { DB::rollBack(); } }
        finally { parent::tearDown(); }
    }

    private function nouvelUtilisateur(string $nom,string $groupe): User
    {
        $id=(int)DB::table('users')->insertGetId([
            'nom'=>$nom,'email'=>$nom.'@example.test',
            'password_hash'=>password_hash('FortitudeTests021F!',PASSWORD_ARGON2ID),
            'acces_groupe'=>$groupe,'actif'=>1,
        ]);
        return User::query()->findOrFail($id);
    }

    private function connecter(User $user): void
    {
        $this->actingAs($user)->withSession([
            'societe_active_id'=>$this->societeA,'fortitude_mfa_user_id'=>$user->id,
        ]);
    }

    private function donnees(array $autres=[]): array
    {
        return array_merge([
            'reference'=>'SORTIE-021F-001', 'date_paiement'=>now()->toDateString(),
            'beneficiaire'=>'Prestataire test','libelle'=>'Frais test',
            'categorie'=>'exploitation','montant'=>'150.25',
            'mode_paiement'=>'virement',
        ],$autres);
    }

    private function injecter(int $societe, string $reference, string $montant='30.00'): int
    {
        return (int) DB::table('decaissements_021f')->insertGetId([
            'societe_id'=>$societe,'reference'=>$reference,
            'date_paiement'=>now()->toDateString(),
            'beneficiaire'=>'Test','libelle'=>'Essai','categorie'=>'autre',
            'montant'=>$montant,'mode_paiement'=>'especes','statut'=>'actif',
        ]);
    }

    public function test_presentation_et_synthese_sans_donnees(): void
    {
        $this->connecter($this->direction);
        $this->get('/tresorerie/decaissements')->assertOk()->assertSee('Décaissements');
    }

    public function test_creation_et_audit_sans_modifier_v2(): void
    {
        $this->connecter($this->direction);
        $this->post('/tresorerie/decaissements',$this->donnees())->assertRedirect();
        self::assertSame('150.25',(string)DB::table('decaissements_021f')->where('societe_id',$this->societeA)->value('montant'));
        self::assertSame(1,DB::table('audit_log')->where('table_name','decaissements_021f')->count());
        self::assertSame(0,DB::table('fournisseurs_factures')->where('societe_id',$this->societeA)->count());
    }

    public function test_annulation_auditee_exclue_du_total(): void
    {
        $id=$this->injecter($this->societeA,'ANN-021F','250.00');
        $this->connecter($this->direction);
        $this->patch('/tresorerie/decaissements/'.$id.'/annuler')->assertRedirect();
        self::assertSame('annule',DB::table('decaissements_021f')->where('id',$id)->value('statut'));
        self::assertSame(1,DB::table('audit_log')->where('table_name','decaissements_021f')->where('action','update')->count());
        $rapport=app(SyntheseTresorerie021F::class)->lire($this->societeA,now()->toDateString(),now()->toDateString());
        self::assertSame('0.00',JournalDecaissements021F::netIndicatif((string)$rapport['sorties'],'0.00'));
        $this->patch('/tresorerie/decaissements/'.$id.'/annuler')->assertSessionHasErrors('statut');
    }

    public function test_autre_societe_ni_visible_ni_annulable(): void
    {
        $id=$this->injecter($this->societeB,'EXTERNE-021F','999.00');
        $this->connecter($this->direction);
        $this->get('/tresorerie/decaissements')->assertDontSee('EXTERNE-021F');
        $this->patch('/tresorerie/decaissements/'.$id.'/annuler')->assertNotFound();
        self::assertSame('actif',DB::table('decaissements_021f')->where('id',$id)->value('statut'));
    }

    public function test_lecture_groupe_consulte_mais_ne_modifie_pas(): void
    {
        $this->connecter($this->lecture);
        $this->get('/tresorerie/decaissements')->assertOk();
        $this->post('/tresorerie/decaissements',$this->donnees())->assertForbidden();
    }

    public function test_validation_compte_autre_societe_et_montant(): void
    {
        $compte=(int)DB::table('comptes')->insertGetId([
            'societe_id'=>$this->societeB,'libelle'=>'Banque externe 021F','type'=>'banque','actif'=>1,
        ]);
        $this->connecter($this->direction);
        $this->post('/tresorerie/decaissements',$this->donnees(['compte_id'=>$compte]))
            ->assertSessionHasErrors('compte_id');
        $this->post('/tresorerie/decaissements',$this->donnees(['montant'=>'0']))
            ->assertSessionHasErrors('montant');
        $this->post('/tresorerie/decaissements',$this->donnees(['date_paiement'=>now()->addDay()->toDateString()]))
            ->assertSessionHasErrors('date_paiement');
    }

    public function test_reference_unique_dans_societe_seulement(): void
    {
        $this->injecter($this->societeB,'SORTIE-021F-001');
        $this->connecter($this->direction);
        $this->post('/tresorerie/decaissements',$this->donnees())->assertRedirect();
        $this->post('/tresorerie/decaissements',$this->donnees())->assertSessionHasErrors('reference');
    }

    public function test_credites_seulement_et_sans_double_compte(): void
    {
        DB::table('encaissements')->insert([
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'900.00','statut'=>'credite'],
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'500.00','statut'=>'recu_non_depose'],
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'300.00','statut'=>'depose'],
            ['societe_id'=>$this->societeA,'date_encaissement'=>now()->toDateString(),'montant'=>'100.00','statut'=>'rejete'],
            ['societe_id'=>$this->societeB,'date_encaissement'=>now()->toDateString(),'montant'=>'5000.00','statut'=>'credite'],
        ]);
        $this->injecter($this->societeA,'SORTIE-A','100.15');
        $this->injecter($this->societeB,'SORTIE-B','9000.00');
        $resultat=app(SyntheseTresorerie021F::class)->lire($this->societeA,now()->toDateString(),now()->toDateString());
        self::assertSame('900.00',number_format((float)$resultat['entrees_creditees'],2,'.',''));
        self::assertSame('800.00',number_format((float)$resultat['encaissements_non_deposes']+$resultat['encaissements_deposes'],2,'.',''));
        self::assertSame('799.85',$resultat['net_indicatif']);
    }

    public function test_somme_decimal_exacte_en_centimes(): void
    {
        self::assertSame('0.30',JournalDecaissements021F::netIndicatif('0.40','0.10'));
        self::assertSame('-0.01',JournalDecaissements021F::netIndicatif('0.00','0.01'));
    }
}
```

### FILE: phpunit.fortitude021f.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021F — Journal des décaissements"><file>tests/Feature/Decaissements021FTest.php</file></testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```
