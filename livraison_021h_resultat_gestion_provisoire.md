# Fortitude — Livraison 021-H : Résultat de gestion provisoire

Ce correctif complète les écritures d’exercice sans prétendre produire un bénéfice net certifié.

### FILE: database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php | MODE: create
```php
<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ecritures_resultat_021h', static function (Blueprint $t): void {
            $t->id();
            $t->unsignedTinyInteger('societe_id');
            $t->date('date_comptable');
            $t->string('reference', 80);
            $t->enum('type', ['charge', 'autre_produit', 'reduction_ventes_ht']);
            $t->string('categorie', 40);
            $t->string('libelle', 200);
            $t->decimal('montant_ht', 15, 2);
            $t->string('reference_piece', 120)->nullable();
            $t->enum('source_type', ['aucune', 'facture_fournisseur', 'avoir_client'])->default('aucune');
            $t->unsignedBigInteger('source_id')->nullable();
            // NULL autorise les écritures libres ; une source active ne peut être comptée deux fois.
            $t->string('source_active_unique', 80)->nullable();
            $t->enum('statut', ['actif', 'annule'])->default('actif');
            $t->unsignedInteger('created_by')->nullable();
            $t->unsignedInteger('annule_par')->nullable();
            $t->dateTime('annule_le')->nullable();
            $t->string('motif_annulation', 200)->nullable();
            $t->timestamps();
            $t->unique(['societe_id', 'reference'], 'uq_021h_reference');
            $t->unique(['societe_id', 'source_active_unique'], 'uq_021h_source_active');
            $t->index(['societe_id', 'statut', 'date_comptable'], 'ix_021h_periode');
            $t->index(['societe_id', 'type', 'categorie'], 'ix_021h_categorie');
            $t->foreign('societe_id')->references('id')->on('societes');
            $t->foreign('created_by')->references('id')->on('users');
            $t->foreign('annule_par')->references('id')->on('users');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ecritures_resultat_021h');
    }
};
```

### FILE: app/Support/ResultatGestion021H.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;

/** Calculs en décimales exactes ; l'indicateur ne vaut PAS résultat net certifié. */
final class ResultatGestion021H
{
    public static function montant(string|int|null $valeur): BigDecimal
    {
        return BigDecimal::of((string) ($valeur ?? '0'))->toScale(2);
    }

    public static function indicateur(string $ventes, string $autres, string $reductions, string $charges): string
    {
        return (string) self::montant($ventes)->plus(self::montant($autres))
            ->minus(self::montant($reductions))->minus(self::montant($charges))->toScale(2);
    }

    public static function nomType(string $type): string
    {
        return match ($type) {
            'charge' => 'Charge d’exercice',
            'autre_produit' => 'Autre produit',
            'reduction_ventes_ht' => 'Réduction de ventes HT',
            default => 'Écriture',
        };
    }
}
```

### FILE: app/Services/CompteResultat021H.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\ResultatGestion021H as R;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Résultat de gestion PARTIEL : ventes HT facturées + autres produits saisis
 * moins réductions HT saisies et charges HT constatées/saisies.
 * Pas d'assimilation des décaissements TTC aux charges, ni certification comptable.
 */
final class CompteResultat021H
{
    public const CATEGORIES = [
        'achat' => 'Achats et sous-traitance', 'personnel' => 'Personnel',
        'loyer' => 'Loyers et locaux', 'energie' => 'Énergie et télécoms',
        'administratif' => 'Administration', 'fiscal_hors_tva' => 'Impôts et taxes hors TVA',
        'financier' => 'Charges financières', 'amortissement' => 'Amortissements',
        'autre_charge' => 'Autres charges', 'autre_produit' => 'Autres produits',
        'avoir_ht' => 'Avoir / remise HT',
    ];

    public static function categoriePour(string $type): array
    {
        return match ($type) {
            'charge' => array_diff_key(self::CATEGORIES, array_flip(['autre_produit','avoir_ht'])),
            'autre_produit' => ['autre_produit'=>self::CATEGORIES['autre_produit']],
            'reduction_ventes_ht' => ['avoir_ht'=>self::CATEGORIES['avoir_ht']],
            default => [],
        };
    }

    public function lire(int $societe, int $annee): array
    {
        $du=sprintf('%04d-01-01',$annee); $au=sprintf('%04d-12-31',$annee);
        $lignesFactures=DB::table('factures')->where('societe_id',$societe)
            ->where('origine','facture')->whereBetween('date_facture',[$du,$au])
            ->selectRaw('MONTH(date_facture) AS mois, COALESCE(SUM(montant_ht),0) AS montant')
            ->groupByRaw('MONTH(date_facture)')->get();
        $journal=DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
            ->where('statut','actif')->whereBetween('date_comptable',[$du,$au])
            ->selectRaw('MONTH(date_comptable) AS mois, type, categorie, COALESCE(SUM(montant_ht),0) AS montant')
            ->groupByRaw('MONTH(date_comptable), type, categorie')->get();
        $mois=[];
        for($m=1;$m<=12;$m++) {
            $mois[$m]=['mois'=>$m,'ventes'=>'0.00','autres'=>'0.00','reductions'=>'0.00','charges'=>'0.00','produits'=>'0.00','sorties'=>'0.00','indicateur'=>'0.00'];
        }
        foreach($lignesFactures as $f) {
            $m=(int)$f->mois;
            $mois[$m]['ventes']=(string) R::montant((string)$f->montant);
        }
        $categories=[];
        foreach($journal as $e) {
            $m=(int)$e->mois;
            $cle=match ($e->type) { 'charge'=>'charges', 'autre_produit'=>'autres', default=>'reductions' };
            $mois[$m][$cle]=(string)R::montant($mois[$m][$cle])->plus(R::montant((string)$e->montant))->toScale(2);
            if($e->type==='charge') {
                $cat=(string)$e->categorie;
                $categories[$cat]=(string)R::montant($categories[$cat]??'0')->plus(R::montant((string)$e->montant))->toScale(2);
            }
        }
        $total=['ventes'=>'0.00','autres'=>'0.00','reductions'=>'0.00','charges'=>'0.00'];
        foreach($mois as &$m) {
            foreach(array_keys($total) as $k) {
                $total[$k]=(string)R::montant($total[$k])->plus(R::montant($m[$k]))->toScale(2);
            }
            $m['produits']=(string)R::montant($m['ventes'])->plus(R::montant($m['autres']))->toScale(2);
            $m['sorties']=(string)R::montant($m['reductions'])->plus(R::montant($m['charges']))->toScale(2);
            $m['indicateur']=R::indicateur($m['ventes'],$m['autres'],$m['reductions'],$m['charges']);
        }
        unset($m);
        $total['indicateur']=R::indicateur($total['ventes'],$total['autres'],$total['reductions'],$total['charges']);

        // Contrôles de complétude : une pièce non rapprochée ne peut être assimilée à une charge HT.
        $fournisseursSansClassement=DB::table('fournisseurs_factures as f')
            ->leftJoin('ecritures_resultat_021h as j', static function ($join): void {
                $join->on('j.societe_id','=','f.societe_id')->on('j.source_id','=','f.id')
                    ->where('j.source_type','=','facture_fournisseur')->where('j.statut','=','actif');
            })->where('f.societe_id',$societe)->whereBetween('f.date_facture',[$du,$au])
            ->whereNull('j.id')->count('f.id');
        $avoirsSansClassement=DB::table('avoirs as a')
            ->leftJoin('ecritures_resultat_021h as j', static function ($join): void {
                $join->on('j.societe_id','=','a.societe_id')->on('j.source_id','=','a.id')
                    ->where('j.source_type','=','avoir_client')->where('j.statut','=','actif');
            })->where('a.societe_id',$societe)->whereBetween('a.date_avoir',[$du,$au])
            ->whereNull('j.id')->count('a.id');
        return compact('mois','total','categories','fournisseursSansClassement','avoirsSansClassement');
    }

    public function enregistrer(int $societe,array $donnees,?int $auteur): void
    {
        DB::transaction(function () use ($societe,$donnees,$auteur): void {
            $type=$donnees['type']; $source=$donnees['source_type']??'aucune';
            $id=isset($donnees['source_id']) ? (int)$donnees['source_id'] : null;
            $categorie=$donnees['categorie'];
            if(!array_key_exists($categorie,self::categoriePour($type))) {
                throw ValidationException::withMessages(['categorie'=>'Catégorie incohérente avec le type de l’écriture.']);
            }
            $unique=null;
            if($source==='facture_fournisseur' && $type==='charge' && $id) {
                if(!DB::table('fournisseurs_factures')->where('id',$id)->where('societe_id',$societe)->exists()) {
                    throw ValidationException::withMessages(['source_id'=>'Facture fournisseur absente de la société active.']);
                }
                $unique='F'.$id;
            } elseif($source==='avoir_client' && $type==='reduction_ventes_ht' && $id) {
                if(!DB::table('avoirs')->where('id',$id)->where('societe_id',$societe)->exists()) {
                    throw ValidationException::withMessages(['source_id'=>'Avoir absent de la société active.']);
                }
                $unique='A'.$id;
            } elseif($source!=='aucune' || $id!==null) {
                throw ValidationException::withMessages(['source_type'=>'La source doit correspondre au type et avoir un identifiant valide.']);
            }
            if($unique!==null && DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
                ->where('source_active_unique',$unique)->exists()) {
                throw ValidationException::withMessages(['source_id'=>'Cette pièce possède déjà une écriture active.']);
            }
            DB::table('ecritures_resultat_021h')->insert([
                'societe_id'=>$societe,'date_comptable'=>$donnees['date_comptable'],
                'reference'=>$donnees['reference'],'type'=>$type,'categorie'=>$categorie,
                'libelle'=>$donnees['libelle'],'montant_ht'=>(string)R::montant((string)$donnees['montant_ht']),
                'reference_piece'=>$donnees['reference_piece']??null,
                'source_type'=>$source,'source_id'=>$id,'source_active_unique'=>$unique,
                'created_by'=>$auteur,'created_at'=>now(),'updated_at'=>now(),
            ]);
        });
    }

    public function annuler(int $societe,int $id,?int $auteur,string $motif): void
    {
        DB::transaction(function () use ($societe,$id,$auteur,$motif): void {
            $ligne=DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
                ->where('id',$id)->lockForUpdate()->first();
            if(!$ligne || $ligne->statut!=='actif') { abort(404); }
            DB::table('ecritures_resultat_021h')->where('societe_id',$societe)->where('id',$id)->update([
                'statut'=>'annule','source_active_unique'=>null,'annule_par'=>$auteur,
                'annule_le'=>now(),'motif_annulation'=>$motif,'updated_at'=>now(),
            ]);
        });
    }
}
```

### FILE: app/Http/Controllers/CompteResultat021HController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\CompteResultat021H;
use App\Support\AccesTresorerie;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class CompteResultat021HController extends Controller
{
    private function societe(Request $request,bool $ecrire=false): int
    {
        abort_unless($ecrire ? AccesTresorerie::ecrire($request->user()) : AccesTresorerie::voir($request->user()),403);
        return SocieteActive::id($request->user());
    }

    private function annee(Request $request): int
    {
        $valides=$request->validate(['annee'=>['nullable','integer','between:2020,2100']]);
        return (int)($valides['annee']??now()->year);
    }

    public function index(Request $request,CompteResultat021H $service): View
    {
        $societe=$this->societe($request); $annee=$this->annee($request);
        $bilan=$service->lire($societe,$annee);
        $lignes=DB::table('ecritures_resultat_021h')->where('societe_id',$societe)
            ->whereBetween('date_comptable',[sprintf('%04d-01-01',$annee),sprintf('%04d-12-31',$annee)])
            ->orderByDesc('date_comptable')->orderByDesc('id')->paginate(20)->withQueryString();
        $peutEcrire=AccesTresorerie::ecrire($request->user());
        $fournisseurs= $peutEcrire ? DB::table('fournisseurs_factures')->where('societe_id',$societe)
            ->whereBetween('date_facture',[sprintf('%04d-01-01',$annee),sprintf('%04d-12-31',$annee)])
            ->orderByDesc('date_facture')->limit(100)->get(['id','reference','fournisseur']) : collect();
        $avoirs=$peutEcrire ? DB::table('avoirs')->where('societe_id',$societe)
            ->whereBetween('date_avoir',[sprintf('%04d-01-01',$annee),sprintf('%04d-12-31',$annee)])
            ->orderByDesc('date_avoir')->limit(100)->get(['id','numero']) : collect();
        $maxGraph=1.0;
        foreach($bilan['mois'] as $m) {
            $maxGraph=max($maxGraph,(float)$m['ventes']+(float)$m['autres'],(float)$m['charges']+(float)$m['reductions']);
        }
        return view('resultats021h.index',compact('bilan','lignes','annee','peutEcrire','fournisseurs','avoirs','maxGraph'));
    }

    public function groupe(Request $request,CompteResultat021H $service): View
    {
        abort_unless(in_array((string)$request->user()->acces_groupe,['lecture','complet'],true),403);
        abort_unless(AccesTresorerie::voir($request->user()),403);
        $annee=$this->annee($request);
        $societes=DB::table('societes')->orderBy('nom')->get(['id','nom','code','actif']);
        $rapports=[];
        foreach($societes as $societe) { $rapports[(int)$societe->id]=$service->lire((int)$societe->id,$annee); }
        return view('resultats021h.groupe',compact('annee','societes','rapports'));
    }

    public function store(Request $request,CompteResultat021H $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $data=$request->validate([
            'date_comptable'=>['required','date_format:Y-m-d','before_or_equal:today'],
            'reference'=>['required','string','max:80',Rule::unique('ecritures_resultat_021h','reference')->where('societe_id',$societe)],
            'type'=>['required',Rule::in(['charge','autre_produit','reduction_ventes_ht'])],
            'categorie'=>['required','string','max:40'],
            'libelle'=>['required','string','max:200'],
            'montant_ht'=>['required','numeric','decimal:0,2','gt:0','max:9999999999999.99'],
            'reference_piece'=>['nullable','string','max:120'],
            'source_type'=>['required',Rule::in(['aucune','facture_fournisseur','avoir_client'])],
            'source_id'=>['nullable','integer','min:1'],
        ]);
        $service->enregistrer($societe,$data,(int)$request->user()->id);
        return redirect()->route('resultats021h.index',['annee'=>substr($data['date_comptable'],0,4)])
            ->with('succes','Écriture de gestion enregistrée. Le résultat reste provisoire.');
    }

    public function annuler(Request $request,int $ecriture,CompteResultat021H $service): RedirectResponse
    {
        $societe=$this->societe($request,true);
        $data=$request->validate(['motif_annulation'=>['required','string','min:5','max:200']]);
        $service->annuler($societe,$ecriture,(int)$request->user()->id,$data['motif_annulation']);
        return back()->with('succes','Écriture annulée, historique conservé.');
    }
}
```

### FILE: resources/views/resultats021h/index.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021h.css') }}?v=1">
@php
    $argent = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<div class="rh-container">
    <header class="rh-heading">
        <div><p class="rh-eyebrow">FINANCE / RENTABILITÉ</p><h1>Compte de résultat de gestion</h1>
            <p>Lecture annuelle des produits facturés et des charges comptabilisées, hors flux de trésorerie.</p></div>
        <a href="{{ route('tresorerie021g.index') }}">Consulter les soldes de trésorerie</a>
    </header>
    <div class="rh-warning" role="note"><strong>Résultat partiel, non certifié.</strong>
        Les factures clients sont comptées à leur date de facturation et en HT. Les charges, autres produits et réductions sont comptés seulement après saisie HT dans ce journal. Les factures fournisseurs TTC et les décaissements ne sont jamais comptés automatiquement comme charges. Ce tableau n'est ni un bénéfice net, ni un compte de résultat comptable officiel.</div>
    @if(session('succes'))<p class="rh-success" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="rh-errors" role="alert"><strong>Corriger la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form action="{{ route('resultats021h.index') }}" method="get" class="rh-filter"><label for="annee-rh">Exercice</label><input id="annee-rh" name="annee" type="number" min="2020" max="2100" value="{{ $annee }}" required><button>Actualiser</button></form>
    <div class="rh-kpis">
        <article><span>Factures clients HT (émises)</span><strong>{{ $argent($bilan['total']['ventes']) }} <small>Ar</small></strong></article>
        <article><span>Autres produits HT saisis</span><strong>{{ $argent($bilan['total']['autres']) }} <small>Ar</small></strong></article>
        <article><span>Charges HT saisies</span><strong>{{ $argent($bilan['total']['charges']) }} <small>Ar</small></strong></article>
        <article><span>Solde de gestion partiel</span><strong>{{ $argent($bilan['total']['indicateur']) }} <small>Ar</small></strong><small>Après réductions HT : {{ $argent($bilan['total']['reductions']) }} Ar</small></article>
    </div>
    <div class="rh-alert"><strong>Éléments à examiner avant toute interprétation :</strong>
        <span>{{ $bilan['fournisseursSansClassement'] }} facture(s) fournisseur de l'exercice non rattachée(s) à une écriture de charge.</span>
        <span>{{ $bilan['avoirsSansClassement'] }} avoir(s) client de l'exercice non rattaché(s) à une réduction HT.</span>
        <p>Les salaires, amortissements, provisions, régularisations, taxes hors TVA et opérations intersociétés doivent également être contrôlés. Une facture fournisseur peut être un investissement plutôt qu'une charge.</p>
    </div>
    <section class="rh-card" aria-labelledby="rh-chart-title">
        <h2 id="rh-chart-title">Produits et charges par mois — {{ $annee }}</h2>
        <div class="rh-legend"><span class="rh-income">Produits facturés et saisis</span><span class="rh-expense">Charges et réductions saisies</span></div>
        <div class="rh-chart" role="img" aria-label="Comparaison mensuelle des produits et charges, données détaillées dans la section suivante">
            @foreach($bilan['mois'] as $m)
                <div class="rh-col"><div class="rh-bars">
                    <div class="rh-bar rh-bar-income" style="height:{{ max(0, min(100, ((float)$m['ventes'] + (float)$m['autres']) / $maxGraph * 100)) }}%" title="Produits : {{ $argent($m['produits']) }} Ar"></div>
                    <div class="rh-bar rh-bar-expense" style="height:{{ max(0, min(100, ((float)$m['charges'] + (float)$m['reductions']) / $maxGraph * 100)) }}%" title="Charges et réductions : {{ $argent($m['sorties']) }} Ar"></div>
                </div><small>{{ str_pad((string)$m['mois'],2,'0',STR_PAD_LEFT) }}</small></div>
            @endforeach
        </div>
    </section>
    <details class="rh-section"><summary>Évolution mensuelle détaillée <small>12 mois · montants HT</small></summary><div class="rh-body rh-table"><table><thead><tr><th>Mois</th><th>Facturé HT</th><th>Autres produits</th><th>Réductions HT</th><th>Charges HT</th><th>Solde partiel</th></tr></thead><tbody>
        @foreach($bilan['mois'] as $m)<tr><td>{{ str_pad((string)$m['mois'],2,'0',STR_PAD_LEFT) }}/{{ $annee }}</td><td>{{ $argent($m['ventes']) }}</td><td>{{ $argent($m['autres']) }}</td><td>{{ $argent($m['reductions']) }}</td><td>{{ $argent($m['charges']) }}</td><td>{{ $argent($m['indicateur']) }}</td></tr>@endforeach
    </tbody></table></div></details>
    <details class="rh-section"><summary>Ventilation des charges <small>Catégories des écritures HT</small></summary><div class="rh-body rh-table"><table><thead><tr><th>Nature</th><th>Montant HT (Ar)</th></tr></thead><tbody>
        @forelse($bilan['categories'] as $code=>$valeur)<tr><td>{{ \App\Services\CompteResultat021H::CATEGORIES[$code] ?? $code }}</td><td>{{ $argent($valeur) }}</td></tr>@empty<tr><td colspan="2">Aucune charge constatée dans ce journal.</td></tr>@endforelse
    </tbody></table></div></details>
    <details class="rh-section" @if($errors->any()) open @endif><summary>Journal des écritures de gestion <small>Saisie manuelle et pièces justificatives</small></summary><div class="rh-body">
        <p>Ne ressaisissez pas les factures clients : elles sont intégrées automatiquement. Une sortie bancaire n'est pas nécessairement une charge. Une écriture liée à une pièce fournisseur ou à un avoir est autorisée une seule fois à l'état actif.</p>
        <div class="rh-table"><table><thead><tr><th>Date</th><th>Référence</th><th>Type / catégorie</th><th>Libellé</th><th>Montant HT</th><th>Pièce</th><th>État</th><th></th></tr></thead><tbody>
        @forelse($lignes as $l)<tr><td>{{ $l->date_comptable }}</td><td>{{ $l->reference }}</td><td>{{ \App\Support\ResultatGestion021H::nomType($l->type) }} · {{ \App\Services\CompteResultat021H::CATEGORIES[$l->categorie] ?? $l->categorie }}</td><td>{{ $l->libelle }}</td><td>{{ $argent($l->montant_ht) }}</td><td>{{ $l->reference_piece ?? '—' }}</td><td>{{ $l->statut }}</td><td>
            @if($peutEcrire && $l->statut==='actif')<form method="post" action="{{ route('resultats021h.annuler',$l->id) }}">@csrf @method('PATCH')<input name="motif_annulation" type="text" minlength="5" maxlength="200" required aria-label="Motif de l'annulation" placeholder="Motif d'annulation"><button type="submit">Annuler</button></form>@endif
        </td></tr>@empty<tr><td colspan="8">Aucune écriture pour cet exercice.</td></tr>@endforelse
        </tbody></table></div>
        {{ $lignes->links() }}
        @if($peutEcrire)
        <details class="rh-nested" @if($errors->any()) open @endif><summary>Ajouter une écriture de gestion</summary>
            <form method="post" action="{{ route('resultats021h.store') }}" class="rh-form">@csrf
                <label>Date comptable<input type="date" name="date_comptable" value="{{ old('date_comptable',now()->toDateString()) }}" max="{{ now()->toDateString() }}" required></label>
                <label>Référence unique<input name="reference" maxlength="80" value="{{ old('reference') }}" required></label>
                <label>Type<select name="type" required>
                    @foreach(['charge'=>'Charge HT','autre_produit'=>'Autre produit HT','reduction_ventes_ht'=>'Réduction de ventes HT'] as $key=>$nom)<option value="{{ $key }}" @selected(old('type','charge')===$key)>{{ $nom }}</option>@endforeach
                </select></label>
                <label>Catégorie<select name="categorie" required>
                    @foreach(\App\Services\CompteResultat021H::CATEGORIES as $key=>$nom)<option value="{{ $key }}" @selected(old('categorie','achat')===$key)>{{ $nom }}</option>@endforeach
                </select><small>La catégorie doit correspondre au type sélectionné.</small></label>
                <label>Montant HT (Ar)<input name="montant_ht" type="number" min="0.01" step="0.01" value="{{ old('montant_ht') }}" required></label>
                <label>Libellé<input name="libelle" maxlength="200" value="{{ old('libelle') }}" required></label>
                <label>Source<select name="source_type"><option value="aucune">Écriture libre / pièce externe</option><option value="facture_fournisseur">Facture fournisseur</option><option value="avoir_client">Avoir client</option></select></label>
                <label>Identifiant de la pièce source<input type="number" name="source_id" min="1" value="{{ old('source_id') }}" list="rh-pieces" placeholder="ID exact, facultatif pour une écriture libre"><small>Sélectionner le type de source correspondant.</small></label>
                <datalist id="rh-pieces">
                    @foreach($fournisseurs as $f)<option value="{{ $f->id }}" label="Fournisseur : {{ $f->reference }} · {{ $f->fournisseur }}"></option>@endforeach
                    @foreach($avoirs as $a)<option value="{{ $a->id }}" label="Avoir : {{ $a->numero }}"></option>@endforeach
                </datalist>
                <label>Référence du justificatif<input name="reference_piece" maxlength="120" value="{{ old('reference_piece') }}"></label>
                <div class="rh-full"><p>Pour une source liée, utiliser l'ID présent dans Fortitude. Le montant HT doit être déterminé sur la pièce ; la TVA et les investissements ne se traitent pas comme des charges HT automatiquement.</p><button type="submit">Enregistrer l'écriture</button></div>
            </form>
        </details>
        @endif
    </div></details>
    <details class="rh-section"><summary>Méthode et limites du résultat <small>À lire avant toute décision</small></summary><div class="rh-body">
        <p><strong>Ventes :</strong> factures clients de l'année, origine « facture », montant HT brut, indépendamment du paiement. Les reprises Sage sont exclues.</p>
        <p><strong>Réductions :</strong> seule une écriture manuelle « réduction de ventes HT » impacte l'indicateur. Les avoirs enregistrés en TTC ne peuvent pas être convertis systématiquement en HT sans connaître leur ventilation de TVA.</p>
        <p><strong>Charges :</strong> écriture datée de constatation HT, distincte de la date du paiement. Les factures fournisseurs et les décaissements ne sont jamais additionnés une seconde fois. Les immobilisations, remboursements d'emprunts et virements ne sont pas automatiquement des charges.</p>
        <p><strong>Complétude :</strong> vérifier salaires, charges sociales, taxes, amortissements, régularisations, provisions, revenus non facturés et opérations internes. Les rattachements à des pièces servent au contrôle ; ils ne certifient pas l'exhaustivité.</p>
        <p>Le solde partiel est une aide au pilotage, pas une certification comptable. Pour un bénéfice net officiel, prévoir le grand livre, les écritures comptables complètes et la validation d'un comptable.</p>
    </div></details>
</div>
@endsection
```

### FILE: resources/views/resultats021h/groupe.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021h.css') }}?v=1">
@php
    $argent = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<div class="rh-container"><header class="rh-heading"><div><p class="rh-eyebrow">DIRECTION / GROUPE</p><h1>Comparaison des résultats de gestion</h1><p>Comparatif des sociétés sur le même exercice.</p></div><a href="{{ route('holding.index') }}">Vue Holding</a></header>
<div class="rh-warning"><strong>Comparaison indicative, non consolidée.</strong> Les sociétés peuvent présenter des écritures manquantes et les transactions intersociétés ne sont pas neutralisées. Aucune somme de groupe ne peut être présentée ici comme un bénéfice consolidé.</div>
<form method="get" action="{{ route('resultats021h.groupe') }}" class="rh-filter"><label for="rh-annee-g">Exercice</label><input type="number" name="annee" id="rh-annee-g" min="2020" max="2100" value="{{ $annee }}" required><button type="submit">Comparer</button></form>
<section class="rh-card"><h2>Sociétés du groupe — {{ $annee }}</h2><div class="rh-table"><table><thead><tr><th>Société</th><th>Facturé HT</th><th>Autres produits HT</th><th>Réductions HT</th><th>Charges HT</th><th>Solde partiel</th><th>Pièces fournisseurs non classées</th><th>Avoirs non ventilés HT</th></tr></thead><tbody>
@foreach($societes as $s)
@php
    $b=$rapports[(int)$s->id];
@endphp
<tr><td><strong>{{ $s->nom }}</strong> @unless($s->actif)<small>(inactive)</small>@endunless</td><td>{{ $argent($b['total']['ventes']) }}</td><td>{{ $argent($b['total']['autres']) }}</td><td>{{ $argent($b['total']['reductions']) }}</td><td>{{ $argent($b['total']['charges']) }}</td><td><strong>{{ $argent($b['total']['indicateur']) }}</strong></td><td>{{ $b['fournisseursSansClassement'] }}</td><td>{{ $b['avoirsSansClassement'] }}</td></tr>
@endforeach
</tbody></table></div></section>
<details class="rh-section"><summary>Ce que mesure la comparaison</summary><div class="rh-body"><p>Chaque ligne reprend la même formule par société : factures clients HT + autres produits saisis − réductions HT saisies − charges HT saisies. Il ne s'agit ni de la trésorerie, ni d'un résultat net confirmé. Les retraitements de consolidation et la vérification des écritures manquantes restent nécessaires.</p></div></details>
</div>
@endsection
```

### FILE: public/css/fortitude021h.css | MODE: create
```css
.rh-container{max-width:1450px;margin:0 auto;color:#293448}.rh-heading{display:flex;align-items:end;justify-content:space-between;gap:1rem;margin-bottom:1.2rem;flex-wrap:wrap}.rh-heading h1{font-size:clamp(1.4rem,2.5vw,2rem);margin:.1rem 0 .3rem}.rh-heading p{margin:0;color:#667184}.rh-eyebrow{letter-spacing:.11em;font-weight:700;font-size:.73rem}.rh-heading a{color:#263b64}.rh-warning,.rh-alert{border:1px solid #d4d7dc;border-radius:9px;padding:1rem;background:#fffefa;margin:1rem 0;line-height:1.55}.rh-warning strong{color:#8a4625}.rh-alert span{display:block}.rh-alert p{margin:.5rem 0 0;color:#667184}.rh-success{padding:1rem;border:1px solid #99bba7;border-radius:8px}.rh-errors{padding:1rem;background:#fff4f0;border:1px solid #dfada8;border-radius:8px}.rh-filter{display:flex;align-items:center;gap:.7rem;margin:1rem 0}.rh-filter input{max-width:115px}.rh-container input,.rh-container select{padding:.55rem;border:1px solid #c9d0d8;border-radius:6px;background:#fff;max-width:100%;color:#253144}.rh-container button{background:#273954;color:#fff;border:0;padding:.6rem .8rem;border-radius:6px;cursor:pointer}.rh-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.7rem}.rh-kpis article{border:1px solid #dededb;background:#fffefa;border-radius:9px;padding:1rem;min-width:0}.rh-kpis article span{display:block;font-size:.82rem;color:#687284}.rh-kpis article strong{display:block;font-size:clamp(1.05rem,1.6vw,1.45rem);overflow-wrap:anywhere;margin:.45rem 0}.rh-kpis article small{font-size:.72rem;font-weight:400;color:#697284}.rh-card,.rh-section{border:1px solid #dededb;background:#fffefa;border-radius:9px;margin:1rem 0;padding:1rem}.rh-card h2{font-size:1.06rem;margin:0 0 .8rem}.rh-section{padding:0}.rh-section>summary,.rh-nested>summary{padding:1rem;cursor:pointer;font-weight:700;display:flex;align-items:center;justify-content:space-between;gap:.5rem}.rh-section>summary small{font-weight:400;color:#647186}.rh-body{padding:0 1rem 1rem}.rh-table{overflow:auto}.rh-table table{width:100%;border-collapse:collapse;min-width:750px;font-size:.85rem}.rh-table th{text-align:left;background:#f5f4f0;color:#364458}.rh-table td,.rh-table th{padding:.65rem;border-bottom:1px solid #eceae5;vertical-align:top}.rh-table form{display:grid;gap:.35rem;min-width:160px}.rh-legend{display:flex;gap:1.3rem;font-size:.8rem}.rh-legend span:before{content:'';display:inline-block;width:9px;height:9px;margin-right:7px;border-radius:2px;background:#527c8b}.rh-legend .rh-expense:before{background:#b88b64}.rh-chart{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));gap:8px;min-height:195px;margin:.85rem 0}.rh-col{display:flex;flex-direction:column;text-align:center;min-width:0}.rh-col small{margin-top:.3rem}.rh-bars{height:158px;display:flex;align-items:flex-end;justify-content:center;gap:3px;border-bottom:1px solid #cfd4d9}.rh-bar{width:36%;min-height:0;border-radius:3px 3px 0 0}.rh-bar-income{background:#527c8b}.rh-bar-expense{background:#b88b64}.rh-nested{border:1px solid #dededb;border-radius:8px;margin:1rem 0}.rh-form{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:1rem;padding:1rem}.rh-form label{display:flex;flex-direction:column;gap:.3rem;font-size:.85rem}.rh-form label small{color:#6a7585}.rh-form .rh-full{grid-column:1/-1}.rh-form p{color:#677285;line-height:1.5}@media(max-width:960px){.rh-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.rh-form{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:600px){.rh-kpis,.rh-form{grid-template-columns:1fr}.rh-heading{align-items:start}.rh-chart{gap:2px}.rh-bars{gap:1px}}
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

### FILE: tests/Feature/CompteResultat021HFeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\CompteResultat021H;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class CompteResultat021HFeatureTest extends TestCase
{
    private int $societe;

    protected function setUp(): void
    {
        parent::setUp();
        if(DB::connection()->getDatabaseName()!=='fortitude_test') {
            throw new \LogicException('ARRÊT : la base de test doit être fortitude_test.');
        }
        DB::beginTransaction();
        // Réutiliser une société existante : la création d'un ID TINYINT ferait avancer
        // AUTO_INCREMENT même après rollback, comme observé dans les tests 021.
        $id=DB::table('societes')->orderBy('id')->value('id');
        if($id===null) { throw new \LogicException('ARRÊT : fortitude_test nécessite une société existante.'); }
        $this->societe=(int)$id;
    }

    protected function tearDown(): void
    {
        if(DB::transactionLevel()>0) { DB::rollBack(); }
        parent::tearDown();
    }

    private function entree(string $reference,string $type,string $categorie,string $montant,string $source='aucune',?int $sourceId=null): array
    {
        return ['date_comptable'=>'2026-03-05','reference'=>$reference,'type'=>$type,'categorie'=>$categorie,
            'libelle'=>'Écriture de recette de test','montant_ht'=>$montant,'source_type'=>$source,
            'source_id'=>$sourceId,'reference_piece'=>'PIECE-TEST'];
    }

    public function test_facture_ht_charge_et_reduction_produisent_le_resultat_attendu(): void
    {
        $s=new CompteResultat021H();
        $avant=$s->lire($this->societe,2026);
        $client=DB::table('clients')->insertGetId(['societe_id'=>$this->societe,'code'=>'TEST-RH','nom'=>'Client de test']);
        DB::table('factures')->insert([
            ['societe_id'=>$this->societe,'numero'=>'RH-F-001','client_id'=>$client,'date_facture'=>'2026-03-02','montant_ht'=>'1000.00','tva'=>'200.00','origine'=>'facture'],
            ['societe_id'=>$this->societe,'numero'=>'RH-REP-01','client_id'=>$client,'date_facture'=>'2026-03-02','montant_ht'=>'900.00','tva'=>'0.00','origine'=>'reprise_solde'],
        ]);
        $s=new CompteResultat021H();
        $s->enregistrer($this->societe,$this->entree('RH-C-001','charge','personnel','400.00'),null);
        $s->enregistrer($this->societe,$this->entree('RH-P-001','autre_produit','autre_produit','100.00'),null);
        $s->enregistrer($this->societe,$this->entree('RH-A-001','reduction_ventes_ht','avoir_ht','50.00'),null);
        $b=$s->lire($this->societe,2026);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['ventes'])->plus('1000.00')->toScale(2),$b['total']['ventes']);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['charges'])->plus('400.00')->toScale(2),$b['total']['charges']);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['indicateur'])->plus('650.00')->toScale(2),$b['total']['indicateur']);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['mois'][3]['indicateur'])->plus('650.00')->toScale(2),$b['mois'][3]['indicateur']);
    }

    public function test_source_fournisseur_non_duplicable_et_annulation_traçable(): void
    {
        $s=new CompteResultat021H();
        $avant=$s->lire($this->societe,2026);
        $facture=DB::table('fournisseurs_factures')->insertGetId([
            'societe_id'=>$this->societe,'reference'=>'RH-FRN-001','fournisseur'=>'Fournisseur test',
            'date_facture'=>'2026-03-04','montant_ttc'=>'120.00',
        ]);
        $s->enregistrer($this->societe,$this->entree('RH-C-002','charge','achat','100.00','facture_fournisseur',$facture),null);
        try {
            $s->enregistrer($this->societe,$this->entree('RH-C-003','charge','achat','100.00','facture_fournisseur',$facture),null);
            self::fail('Une source active ne doit pas être doublonnée.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('source_id',$e->errors());
        }
        $id=(int)DB::table('ecritures_resultat_021h')->where('societe_id',$this->societe)->value('id');
        $s->annuler($this->societe,$id,null,'Erreur de classement');
        $ligne=DB::table('ecritures_resultat_021h')->where('id',$id)->first();
        self::assertSame('annule',$ligne->statut);
        self::assertSame('Erreur de classement',$ligne->motif_annulation);
        $s->enregistrer($this->societe,$this->entree('RH-C-004','charge','achat','80.00','facture_fournisseur',$facture),null);
        self::assertSame((string)\Brick\Math\BigDecimal::of($avant['total']['charges'])->plus('80.00')->toScale(2),$s->lire($this->societe,2026)['total']['charges']);
    }

    public function test_vues_blade_compilent_en_php_valide(): void
    {
        foreach(['index','groupe'] as $nom) {
            $chemin=resource_path('views/resultats021h/'.$nom.'.blade.php');
            $compile=Blade::compileString((string)file_get_contents($chemin));
            try {
                // Le code est analysé mais jamais exécuté. Aucun accès aux données affichées.
                eval('if (false) { ?>'.$compile.'<?php }');
            } catch (\ParseError $e) {
                self::fail('Erreur de compilation Blade dans '.$nom.' : '.$e->getMessage());
            }
            self::assertNotSame('',$compile);
        }
    }
}
```

### FILE: phpunit.fortitude021h.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021H — Résultat de gestion"><file>tests/Unit/CompteResultat021HTest.php</file><file>tests/Feature/CompteResultat021HFeatureTest.php</file></testsuite></testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

### FILE: tests/Unit/CompteResultat021HTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CompteResultat021H;
use App\Support\ResultatGestion021H;
use PHPUnit\Framework\TestCase;

final class CompteResultat021HTest extends TestCase
{
    private function fichier(string $chemin): string
    {
        return (string)file_get_contents(dirname(__DIR__,2).'/'.$chemin);
    }

    public function test_calcul_decimal_exact_sans_float(): void
    {
        self::assertSame('1000.02',ResultatGestion021H::indicateur('1000.01','0.02','0.01','0.00'));
    }

    public function test_resultat_peut_etre_negatif(): void
    {
        self::assertSame('-500.00',ResultatGestion021H::indicateur('100.00','0.00','0.00','600.00'));
    }

    public function test_categories_de_charges_separees_des_produits(): void
    {
        self::assertArrayHasKey('personnel',CompteResultat021H::categoriePour('charge'));
        self::assertArrayNotHasKey('autre_produit',CompteResultat021H::categoriePour('charge'));
        self::assertArrayHasKey('avoir_ht',CompteResultat021H::categoriePour('reduction_ventes_ht'));
    }

    public function test_facturation_ht_exclut_reprise_sage_et_compte_par_date(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringContainsString("->where('origine','facture')",$s);
        self::assertStringContainsString('SUM(montant_ht)',$s);
        self::assertStringContainsString('whereBetween',$s);
    }

    public function test_aucune_tva_ni_decaissement_assimile_aux_charges_automatiquement(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringNotContainsString("DB::table('decaissements_021f')",$s);
        self::assertStringNotContainsString('SUM(montant_ttc)',$s);
        self::assertStringContainsString("->where('statut','actif')",$s);
    }

    public function test_isolation_societe_lecture_et_ecriture(): void
    {
        $service=$this->fichier('app/Services/CompteResultat021H.php');
        $controller=$this->fichier('app/Http/Controllers/CompteResultat021HController.php');
        self::assertGreaterThanOrEqual(3,substr_count($service,"where('societe_id',"));
        self::assertStringContainsString('SocieteActive::id',$controller);
        self::assertStringContainsString('AccesTresorerie::ecrire',$controller);
        self::assertStringContainsString('AccesTresorerie::voir',$controller);
    }

    public function test_annulation_ne_detruit_pas_une_ecriture(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringContainsString("'statut'=>'annule'",$s);
        self::assertStringContainsString('lockForUpdate',$s);
        self::assertStringNotContainsString('->delete()',$s);
    }

    public function test_unicite_reference_et_piece_active_garantie_par_bdd(): void
    {
        $s=$this->fichier('database/migrations/2026_11_01_021800_create_ecritures_resultat_021h.php');
        self::assertStringContainsString('uq_021h_reference',$s);
        self::assertStringContainsString('uq_021h_source_active',$s);
    }

    public function test_groupe_access_reserve_aux_habilitations_de_groupe(): void
    {
        $s=$this->fichier('app/Http/Controllers/CompteResultat021HController.php');
        self::assertStringContainsString("['lecture','complet']",$s);
        self::assertStringContainsString('abort_unless',$s);
        self::assertStringContainsString("'societes'",$s);
    }

    public function test_vue_annonce_le_resultat_partiel_non_certifie(): void
    {
        $s=$this->fichier('resources/views/resultats021h/index.blade.php');
        self::assertStringContainsString('Résultat partiel, non certifié',$s);
        self::assertStringContainsString('Méthode et limites du résultat',$s);
        self::assertSame(1,substr_count($s,'@section('));
        self::assertSame(1,substr_count($s,'@endsection'));
    }

    public function test_references_documentaires_verifiees_en_bdd(): void
    {
        $s=$this->fichier('app/Services/CompteResultat021H.php');
        self::assertStringContainsString("DB::table('fournisseurs_factures')",$s);
        self::assertStringContainsString("DB::table('avoirs')",$s);
        self::assertStringContainsString("'source_active_unique'",$s);
    }

    public function test_routes_avec_auth_mfa_et_limitation_de_debit(): void
    {
        $s=$this->fichier('routes/web.php');
        self::assertStringContainsString('ROUTES-COMPTE-RESULTAT-021H',$s);
        self::assertStringContainsString("->name('resultats021h.index')",$s);
        self::assertStringContainsString("->name('resultats021h.groupe')",$s);
        self::assertStringContainsString("->name('resultats021h.store')",$s);
        self::assertStringContainsString('VerifierMfaFortitude::class',$s);
    }
}
```
