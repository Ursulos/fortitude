# FORTITUDE — LIVRAISON 021-L : PILOTAGE GLOBAL DE DIRECTION ET HOLDING

**Prérequis :** livraisons 021-F, 021-H, 021-I, 021-J et 021-K + 021K-A installées et migrations appliquées dans les deux bases. Le code part de `routes/web.php` et de `resources/views/layouts/navigation019.blade.php` de la livraison 021-K ; sauvegarder toute modification locale de ces deux fichiers avant remplacement.

**Périmètre :** `/direction/pilotage` (direction de la société active) et `/direction/groupe` (lecture Holding autorisée), indicateurs financiers, commerciaux, stock, résiliations, tickets SAV, graphiques mensuels sans données, détail via accordéons. Toutes les routes sont **GET** et héritent des middlewares auth, MFA, lecture groupe et limitation de débit. **Aucune migration MySQL.**

**Définitions :** facturé HT exclut les reprises Sage ; encaissé TTC = crédits seulement ; créances échues = état actuel toutes années ; décaissements TTC = journal 021-F ; résultat de gestion HT = 021-H provisoire ; proformas = production commerciale non facturation ; matériel installé = sorties installation moins retours enregistrés ; dossiers validés non clôturés ≠ quantité manquante. Holding = addition par société **sans élimination des opérations intragroupe**, pas consolidation comptable.

**Sécurité :** chaque requête porte `societe_id`, le contrôle de la société active se fait dans le contrôleur, la vue Holding exige `acces_groupe=lecture|complet` et n'introduit aucune écriture. Aucune donnée du classeur confidentiel n'est incluse.

**Tests :** `vendor\bin\phpunit -c phpunit.fortitude021l.xml` ; 6 unitaires + 3 intégration sur `fortitude_test` seulement, sauvegarde et base de production non touchées. Vérifier `/direction/pilotage`, `/direction/groupe` et `php artisan view:cache`. Les tests MySQL réels restent à exécuter sur Windows.

### FILE: app/Support/AccesDirection021L.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Reporting stratégique : accès direction locale ou lecture/complet groupe, sans écriture. */
final class AccesDirection021L
{
    public static function societe(User $user): bool
    {
        if (! $user->actif) { return false; }
        if (in_array((string) $user->acces_groupe, ['lecture','complet'], true)) { return true; }
        return DB::table('user_societes')->where('user_id',$user->id)
            ->where('societe_id',SocieteActive::id($user))->where('role','direction')->exists();
    }

    public static function groupe(User $user): bool
    {
        return (bool) $user->actif && in_array((string)$user->acces_groupe,['lecture','complet'],true);
    }
}
```

### FILE: app/Support/IndicateursDirection021L.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

final class IndicateursDirection021L
{
    public static function ajouter(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->plus($b)->toScale(2,RoundingMode::HalfUp);
    }

    public static function produit(string $a, string $b): string
    {
        return (string) BigDecimal::of($a)->multipliedBy($b)->toScale(2,RoundingMode::HalfUp);
    }

    public static function somme(iterable $lignes, string $champ): string
    {
        $resultat='0.00';
        foreach ($lignes as $ligne) { $resultat=self::ajouter($resultat,(string)($ligne->{$champ}??'0')); }
        return $resultat;
    }

    public static function variation(string $actuel, string $precedent): ?float
    {
        if (BigDecimal::of($precedent)->isZero()) { return null; }
        return round(((float)$actuel - (float)$precedent) / (float)$precedent * 100,1);
    }

    /** Jamais de max(1, ...[]) : permet des séries mensuelles vides. */
    public static function maximum(array $mois): float
    {
        return max(array_merge([1.0], array_map(static fn(array $m): float => max(0.0,(float)$m['ht']),$mois)));
    }

    public static function consolidation(array $rapports): array
    {
        $cles=['facture_ht','encaisse_credite','decaisse_ttc','impaye_echu','total_du',
            'resultat_provisoire','production_validee_ht','recurrent_expose_mensuel','stock_valeur_indicative','materiel_installe'];
        $totaux=array_fill_keys($cles,'0.00');
        $compteurs=['resiliations'=>0,'dossiers_restitution'=>0,'articles_alerte'=>0,
            'tickets_ouverts'=>0,'proformas_non_attribuees'=>0];
        foreach ($rapports as $rapport) {
            foreach ($cles as $cle) { $totaux[$cle]=self::ajouter($totaux[$cle],$rapport[$cle]); }
            foreach ($compteurs as $cle=>$_) { $compteurs[$cle]+=$rapport[$cle]; }
        }
        return $totaux+$compteurs;
    }
}
```

### FILE: app/Services/PilotageDirection021L.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\IndicateursDirection021L as I;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord de direction : lecture uniquement, chaque source limitée à la société.
 * Les flux TTC, production HT, créances à date et résultat partiel sont séparés.
 */
final class PilotageDirection021L
{
    public function __construct(
        private readonly PerformanceCommerciale021K $commercial,
        private readonly CompteResultat021H $resultat,
        private readonly SyntheseTresorerie021F $tresorerie,
        private readonly StockMateriel021I $stock,
    ) {}

    public function lire(int $societe,int $annee): array
    {
        $debut=sprintf('%04d-01-01',$annee);
        $fin=sprintf('%04d-12-31',$annee);
        $precedent=sprintf('%04d-01-01',$annee-1);
        $precedentFin=sprintf('%04d-12-31',$annee-1);
        $factures=DB::table('factures')->where('societe_id',$societe)->where('origine','facture');
        $factureHt=(string)(clone $factures)->whereBetween('date_facture',[$debut,$fin])->sum('montant_ht');
        $facturePrec=(string)(clone $factures)->whereBetween('date_facture',[$precedent,$precedentFin])->sum('montant_ht');
        $groupesMois=(clone $factures)->whereBetween('date_facture',[$debut,$fin])
            ->selectRaw('MONTH(date_facture) AS mois, COALESCE(SUM(montant_ht),0) AS ht')
            ->groupByRaw('MONTH(date_facture)')->get()->keyBy('mois');
        $mois=[];
        for ($m=1;$m<=12;$m++) {
            $mois[]=['numero'=>$m,'label'=>sprintf('%02d',$m),'ht'=>(string)($groupesMois->get($m)->ht??'0.00')];
        }
        $tres=$this->tresorerie->lire($societe,$debut,$fin);
        $creances=DB::table('v_recouvrement_clients')->where('societe_id',$societe)
            ->selectRaw('COALESCE(SUM(impaye_echu),0) AS impaye_echu')
            ->selectRaw('COALESCE(SUM(total_du),0) AS total_du')->first();
        $res=$this->resultat->lire($societe,$annee);
        $ventes=$this->commercial->lire($societe,sprintf('%04d-01',$annee),sprintf('%04d-12',$annee),null);
        $stock=$this->stock->inventaire($societe);
        $installe=$this->stock->materielClients($societe);
        $alerte=0;
        $sansPrix=0;
        $stockVal='0.00';
        foreach ($stock as $article) {
            if ((bool)$article->actif && (float)$article->disponible <= (float)($article->seuil_alerte??-1)) { $alerte++; }
            if ($article->prix_achat === null && (float)$article->disponible > 0) { $sansPrix++; }
            if ($article->prix_achat !== null && (float)$article->disponible > 0) {
                $stockVal=I::ajouter($stockVal,I::produit((string)$article->disponible,(string)$article->prix_achat));
            }
        }
        $quantiteInstallee='0.00';
        foreach($installe as $article) { $quantiteInstallee=I::ajouter($quantiteInstallee,(string)$article->installe); }
        $resiliations=DB::table('dossiers_resiliation_021j')->where('societe_id',$societe)
            ->where('nature','resiliation')->whereIn('statut',['validee','cloturee'])
            ->whereBetween('date_effet',[$debut,$fin])->count();
        $dossiersRestitution=DB::table('dossiers_resiliation_021j')->where('societe_id',$societe)
            ->whereIn('nature',['resiliation','retrait'])->where('statut','validee')->count();
        $tickets=DB::table('tickets_services')->where('societe_id',$societe)
            ->whereIn('statut',['ouvert','en_cours'])->count();
        $commerciaux=$ventes['rows'];
        usort($commerciaux,static fn(object $a,object $b): int => (float)$b->proformas_ht <=> (float)$a->proformas_ht);
        $productionTotale='0.00';
        foreach($ventes['months'] as $m){$productionTotale=I::ajouter($productionTotale,(string)$m['montant']);}
        return [
            'annee'=>$annee,'mois'=>$mois,'facture_ht'=>I::ajouter('0.00',$factureHt),
            'facture_precedent_ht'=>I::ajouter('0.00',$facturePrec),
            'variation_facture'=>I::variation($factureHt,$facturePrec),
            'encaisse_credite'=>(string)$tres['entrees_creditees'],'decaisse_ttc'=>(string)$tres['sorties'],
            'impaye_echu'=>(string)$creances->impaye_echu,'total_du'=>(string)$creances->total_du,
            'resultat_provisoire'=>(string)$res['total']['indicateur'],
            'factures_fournisseur_non_classees'=>(int)$res['fournisseursSansClassement'],
            'avoirs_non_classes'=>(int)$res['avoirsSansClassement'],
            'production_validee_ht'=>$productionTotale,
            'production_attribuee_ht'=>$ventes['total_attribue'],
            'proformas_non_attribuees'=>(int)$ventes['non_attribues']['proformas'],
            'recurrent_expose_mensuel'=>$ventes['recurrent_perdu'],
            'resiliations'=>(int)$resiliations,'dossiers_restitution'=>(int)$dossiersRestitution,
            'articles_alerte'=>$alerte,'stock_valeur_indicative'=>$stockVal,
            'articles_sans_prix'=>$sansPrix,'materiel_installe'=>$quantiteInstallee,
            'tickets_ouverts'=>(int)$tickets,'commerciaux'=>array_slice($commerciaux,0,8),
        ];
    }
}
```

### FILE: app/Http/Controllers/PilotageDirection021LController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\PilotageDirection021L;
use App\Support\AccesDirection021L as Acces;
use App\Support\IndicateursDirection021L as I;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PilotageDirection021LController extends Controller
{
    private function annee(Request $request): int
    {
        $v=$request->validate(['annee'=>['nullable','integer','between:2020,2100']]);
        return (int)($v['annee']??now()->year);
    }

    public function index(Request $request,PilotageDirection021L $service): View
    {
        abort_unless(Acces::societe($request->user()),403);
        $annee=$this->annee($request);
        $societe=SocieteActive::id($request->user());
        abort_unless(DB::table('societes')->where('id',$societe)->where('actif',1)->exists(),403);
        $nomSociete=(string) DB::table('societes')->where('id',$societe)->value('nom');
        $rapport=$service->lire($societe,$annee);
        $maximum=I::maximum($rapport['mois']);
        return view('direction021l/index',compact('annee','nomSociete','rapport','maximum'));
    }

    public function groupe(Request $request,PilotageDirection021L $service): View
    {
        abort_unless(Acces::groupe($request->user()),403);
        $annee=$this->annee($request);
        $societes=DB::table('societes')->where('actif',1)->orderBy('nom')->get(['id','nom','code']);
        $rapports=[];
        foreach($societes as $s){
            $rapports[]=['id'=>(int)$s->id,'nom'=>(string)$s->nom,'code'=>(string)$s->code,
                'data'=>$service->lire((int)$s->id,$annee)];
        }
        $totaux=I::consolidation(array_column($rapports,'data'));
        return view('direction021l/groupe',compact('annee','rapports','totaux'));
    }
}
```

### FILE: resources/views/direction021l/index.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021l.css') }}?v=1">
<main class="d21">
    <header class="d21-header">
        <div><p class="d21-kicker">FORTITUDE · PILOTAGE DE DIRECTION</p><h1>{{ $nomSociete }}</h1>
            <p>Vue synthétique par société · exercice {{ $annee }}. Les flux, les créances et le résultat ne sont pas interchangeables.</p></div>
        <form method="get" action="{{ route('direction021l.index') }}" class="d21-filter"><label for="annee">Exercice</label>
            <input id="annee" type="number" name="annee" min="2020" max="2100" value="{{ $annee }}" required><button type="submit">Afficher</button></form>
    </header>

    <section class="d21-grid" aria-label="Indicateurs de direction">
        <article class="d21-card"><span>CA facturé HT · {{ $annee }}</span><strong>{{ number_format((float)$rapport['facture_ht'],0,',',' ') }} Ar</strong><small>Factures hors reprise de soldes Sage</small></article>
        <article class="d21-card"><span>Encaissements crédités · TTC</span><strong>{{ number_format((float)$rapport['encaisse_credite'],0,',',' ') }} Ar</strong><small>Crédits datés sur l'exercice, hors rejetés et dépôts non crédités</small></article>
        <article class="d21-card"><span>Créances échues · à ce jour</span><strong>{{ number_format((float)$rapport['impaye_echu'],0,',',' ') }} Ar</strong><small>Toutes années, situation actuelle</small></article>
        <article class="d21-card"><span>Résultat de gestion provisoire · HT</span><strong>{{ number_format((float)$rapport['resultat_provisoire'],0,',',' ') }} Ar</strong><small>Non certifié, selon les écritures classées dans Fortitude</small></article>
    </section>

    <section class="d21-panel">
        <div class="d21-panel-head"><div><h2>Évolution du chiffre d'affaires facturé HT</h2>
            <p>Répartition mensuelle des factures de l'exercice, sans reprises historiques.</p></div>
            <span class="d21-stat">N-1 : {{ number_format((float)$rapport['facture_precedent_ht'],0,',',' ') }} Ar
                @if($rapport['variation_facture']!==null) · {{ number_format($rapport['variation_facture'],1,',',' ') }} % @endif</span></div>
        <div class="d21-chart" role="img" aria-label="Montants facturés HT par mois de janvier à décembre {{ $annee }}">
        @foreach($rapport['mois'] as $m)
            <div class="d21-col" title="{{ $m['label'] }}/{{ $annee }} : {{ number_format((float)$m['ht'],0,',',' ') }} Ar">
                <span>{{ number_format((float)$m['ht'],0,',',' ') }}</span>
                <div class="d21-track"><div class="d21-bar" style="height: {{ min(100, max(0, round((float)$m['ht'] / $maximum * 100))) }}%"></div></div>
                <small>{{ $m['label'] }}</small></div>
        @endforeach
        </div>
    </section>

    <section class="d21-grid d21-grid-secondary" aria-label="Exploitation et commerce">
        <article class="d21-card"><span>Proformas validées HT</span><strong>{{ number_format((float)$rapport['production_validee_ht'],0,',',' ') }} Ar</strong><small>Dont attribuées : {{ number_format((float)$rapport['production_attribuee_ht'],0,',',' ') }} Ar</small></article>
        <article class="d21-card"><span>Résiliations confirmées · {{ $annee }}</span><strong>{{ $rapport['resiliations'] }}</strong><small>Revenu récurrent exposé attribué : {{ number_format((float)$rapport['recurrent_expose_mensuel'],0,',',' ') }} Ar HT/mois</small></article>
        <article class="d21-card"><span>Matériel encore chez les clients</span><strong>{{ number_format((float)$rapport['materiel_installe'],2,',',' ') }}</strong><small>Unités cumulées, articles et sites confondus</small></article>
        <article class="d21-card"><span>Alertes de stock</span><strong>{{ $rapport['articles_alerte'] }}</strong><small>Articles actifs au seuil ou en dessous</small></article>
        <article class="d21-card"><span>Restitutions à suivre</span><strong>{{ $rapport['dossiers_restitution'] }}</strong><small>Dossiers validés non clôturés ; ce n'est pas une quantité de matériel</small></article>
        <article class="d21-card"><span>Tickets SAV ouverts / en cours</span><strong>{{ $rapport['tickets_ouverts'] }}</strong><small>Situation opérationnelle actuelle</small></article>
    </section>

    <details class="d21-panel"><summary>Trésorerie et recouvrement <small>Détails et accès aux pièces</small></summary><div class="d21-inner">
        <div class="d21-metrics"><p><span>Décaissements réellement déclarés TTC · année</span><strong>{{ number_format((float)$rapport['decaisse_ttc'],0,',',' ') }} Ar</strong></p>
            <p><span>Total encore dû · toutes années, à ce jour</span><strong>{{ number_format((float)$rapport['total_du'],0,',',' ') }} Ar</strong></p></div>
        <p class="d21-note">Les encaissements crédités moins les décaissements déclarés ne constituent ni un solde bancaire certifié ni un bénéfice.</p>
        @if(\App\Support\AccesTresorerie::voir(auth()->user()))
            <a href="{{ route('tresorerie021g.index') }}">Soldes et rapprochements</a> ·
            <a href="{{ route('resultats021h.index',['annee'=>$annee]) }}">Résultat détaillé</a>
        @endif
        @can('viewAny',\App\Models\RecouvrementDossier::class)
            · <a href="{{ route('pilotage021c.index',['annee'=>$annee]) }}">Créances et recouvrement</a>
        @endcan
    </div></details>

    <details class="d21-panel"><summary>Stock et résiliations <small>Disponibilités, inventaire et retours</small></summary><div class="d21-inner">
        <div class="d21-metrics"><p><span>Valeur indicative du stock au dépôt</span><strong>{{ number_format((float)$rapport['stock_valeur_indicative'],0,',',' ') }} Ar</strong></p>
            <p><span>Articles avec stock positif sans prix d'achat</span><strong>{{ $rapport['articles_sans_prix'] }}</strong></p></div>
        <p class="d21-note">Valeur indicative = quantités disponibles × prix d'achat renseignés ; ce n'est pas une valorisation comptable des stocks. Une résiliation ne provoque pas à elle seule un retour physique.</p>
        @if(\App\Support\AccesStock021I::voir(auth()->user()))
            <a href="{{ route('stock021i.index') }}">Stock et matériel par client</a> · <a href="{{ route('resiliations021j.index') }}">Résiliations et retours</a>
        @endif
    </div></details>

    <details class="d21-panel"><summary>Performance des commerciaux <small>8 premiers selon production HT attribuée</small></summary><div class="d21-inner d21-scroll">
        <p class="d21-note">L'attribution concerne les proformas validées, pas les encaissements. {{ $rapport['proformas_non_attribuees'] }} proforma(s) non attribuée(s).</p>
        <table><thead><tr><th>Commercial</th><th>Production validée HT</th><th>Objectif HT</th><th>Réalisation</th><th>Contrats démarrés</th><th>Résiliations</th></tr></thead><tbody>
        @forelse($rapport['commerciaux'] as $c)<tr><th>{{ $c->nom }}</th><td>{{ number_format((float)$c->proformas_ht,0,',',' ') }} Ar</td>
            <td>{{ number_format((float)$c->objectif_ht,0,',',' ') }} Ar</td><td>{{ $c->taux_objectif===null ? '—' : number_format($c->taux_objectif,1,',',' ').' %' }}</td>
            <td>{{ $c->contrats }}</td><td>{{ $c->resiliations }}</td></tr>
        @empty<tr><td colspan="6">Aucun commercial enregistré dans cette société.</td></tr>@endforelse
        </tbody></table>
        @if(\App\Support\AccesPerformance021K::voir(auth()->user()))<p><a href="{{ route('performance021k.index',['du'=>$annee.'-01','au'=>$annee.'-12']) }}">Analyse commerciale complète</a></p>@endif
    </div></details>

    <details class="d21-panel"><summary>Fiabilité et définitions des données <small>Limitations du reporting</small></summary><div class="d21-inner">
        <p><strong>Écritures à classer dans le résultat :</strong> {{ $rapport['factures_fournisseur_non_classees'] }} facture(s) fournisseur et {{ $rapport['avoirs_non_classes'] }} avoir(s). Le résultat est provisoire et ne doit jamais être assimilé à un résultat net certifié.</p>
        <p><strong>Facturation :</strong> montants HT des factures émises sur l'année. <strong>Encaissements :</strong> crédits TTC reçus sur l'année, potentiellement liés à d'autres millésimes de facturation.</p>
        <p><strong>Créances :</strong> solde à date, toutes années confondues. <strong>Commercial :</strong> proformas validées, distinctes des factures et des fonds encaissés.</p>
        <p><strong>Stock :</strong> quantités réellement enregistrées dans les mouvements ; l'affectation au contrat individuel doit être contrôlée lorsque plusieurs contrats partagent un site.</p>
    </div></details>
</main>
@endsection
```

### FILE: resources/views/direction021l/groupe.blade.php | MODE: create
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021l.css') }}?v=1">
<main class="d21">
    <header class="d21-header"><div><p class="d21-kicker">FORTITUDE PARTNERS · HOLDING</p><h1>Comparatif de direction</h1>
        <p>Comparaison des sociétés actives pour {{ $annee }}. Les soldes de créances, le stock et le SAV sont des situations à date.</p></div>
        <form method="get" action="{{ route('direction021l.groupe') }}" class="d21-filter"><label for="annee">Exercice</label>
            <input id="annee" type="number" name="annee" min="2020" max="2100" value="{{ $annee }}" required><button type="submit">Afficher</button></form></header>
    <section class="d21-grid" aria-label="Synthèse Holding">
        <article class="d21-card"><span>Facturation globale HT</span><strong>{{ number_format((float)$totaux['facture_ht'],0,',',' ') }} Ar</strong><small>Somme intersociétés, hors reprises</small></article>
        <article class="d21-card"><span>Encaissements crédités TTC</span><strong>{{ number_format((float)$totaux['encaisse_credite'],0,',',' ') }} Ar</strong><small>Flux de l'exercice</small></article>
        <article class="d21-card"><span>Créances échues · à date</span><strong>{{ number_format((float)$totaux['impaye_echu'],0,',',' ') }} Ar</strong><small>Toutes années confondues</small></article>
        <article class="d21-card"><span>Somme des résultats provisoires HT</span><strong>{{ number_format((float)$totaux['resultat_provisoire'],0,',',' ') }} Ar</strong><small>Somme brute non consolidée comptablement, sans élimination intragroupe</small></article>
    </section>
    <section class="d21-panel"><h2>Comparaison par société</h2>
        <p class="d21-note">Données brutes par entité, non retraitées des opérations internes au groupe. Les revenus contractuels perdus sont des estimations mensuelles attribuées.</p>
        <div class="d21-scroll"><table><thead><tr><th>Société</th><th>Facturé HT</th><th>Crédité TTC</th><th>Créances échues</th><th>Résultat provisoire HT</th><th>Proformas validées HT</th><th>Résiliations</th><th>Matériel chez clients</th></tr></thead><tbody>
        @forelse($rapports as $r)<tr><th scope="row">{{ $r['nom'] }} <small>{{ $r['code'] }}</small></th>
            <td>{{ number_format((float)$r['data']['facture_ht'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['encaisse_credite'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['impaye_echu'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['resultat_provisoire'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['production_validee_ht'],0,',',' ') }}</td>
            <td>{{ $r['data']['resiliations'] }}</td><td>{{ number_format((float)$r['data']['materiel_installe'],2,',',' ') }}</td></tr>
        @empty<tr><td colspan="8">Aucune société active.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <details class="d21-panel"><summary>Risques et actions prioritaires <small>Stock · Retours · SAV · Qualité</small></summary><div class="d21-inner d21-scroll">
        <table><thead><tr><th>Société</th><th>Alertes stock</th><th>Dossiers en restitution</th><th>Tickets SAV ouverts</th><th>Proformas sans attribution</th><th>Pièces non classées résultat</th></tr></thead><tbody>
        @foreach($rapports as $r)<tr><th>{{ $r['nom'] }}</th><td>{{ $r['data']['articles_alerte'] }}</td><td>{{ $r['data']['dossiers_restitution'] }}</td><td>{{ $r['data']['tickets_ouverts'] }}</td><td>{{ $r['data']['proformas_non_attribuees'] }}</td>
            <td>{{ $r['data']['factures_fournisseur_non_classees'] + $r['data']['avoirs_non_classes'] }}</td></tr>@endforeach
        </tbody></table>
        <p class="d21-note">Un dossier de résiliation validé mais non clôturé n'indique pas à lui seul combien de matériels sont à récupérer.</p>
    </div></details>
    <details class="d21-panel"><summary>Principes de comparaison <small>Lire avant toute décision comptable</small></summary><div class="d21-inner">
        <p>La vue Holding ne constitue pas des comptes consolidés : les transactions intragroupe ne sont pas éliminées. La somme des résultats de gestion reste provisoire.</p>
        <p>Les encaissements sont TTC et datés du crédit, les factures et proformas sont HT et datées de leur émission ou validation ; leur différence ne représente pas une marge.</p>
        <p>Les stocks, les créances et les tickets ouverts sont consultés à date et ne décrivent pas nécessairement leur situation à la fin de l'exercice sélectionné.</p>
    </div></details>
</main>
@endsection
```

### FILE: public/css/fortitude021l.css | MODE: create
```css
.d21{max-width:1480px;margin:auto;color:#233044;padding:8px 0 40px;font-family:inherit}
.d21-header{display:flex;justify-content:space-between;gap:22px;align-items:end;margin:0 0 22px}
.d21-kicker{letter-spacing:.1em;font-size:.71rem;font-weight:750;color:#64758a;margin:0 0 5px}
.d21 h1{font-size:clamp(1.55rem,2.4vw,2.1rem);margin:0 0 8px;color:#202d43;font-weight:740}
.d21 h2{font-size:1.07rem;margin:0 0 7px;color:#263449}
.d21-header p:not(.d21-kicker){margin:0;color:#607083;max-width:780px;line-height:1.5}
.d21-filter{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.d21-filter label{font-weight:600;font-size:.85rem}
.d21-filter input{width:105px;padding:9px 10px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;color:#233044}
.d21-filter button{padding:10px 14px;border:0;border-radius:6px;background:#243750;color:#fff;font-weight:650;cursor:pointer}
.d21-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px}
.d21-grid-secondary{grid-template-columns:repeat(3,minmax(0,1fr))}
.d21-card,.d21-panel{background:#fff;border:1px solid #e1e5ea;border-radius:8px;box-shadow:0 2px 6px rgba(20,35,60,.025)}
.d21-card{padding:17px 18px;display:flex;flex-direction:column;gap:9px;min-width:0}
.d21-card span{color:#5f7084;font-weight:650;font-size:.83rem}
.d21-card strong{color:#22354d;font-weight:740;font-size:clamp(1.2rem,1.65vw,1.65rem);overflow-wrap:anywhere;line-height:1.2}
.d21-card small{color:#67778a;line-height:1.4}
.d21-panel{padding:19px 21px;margin:0 0 16px}
.d21-panel-head{display:flex;gap:14px;justify-content:space-between;align-items:start}
.d21-panel-head p,.d21-note{font-size:.84rem;color:#657487;line-height:1.5;margin:5px 0 13px}
.d21-stat{font-size:.85rem;color:#394e69;text-align:right}
.d21-chart{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));min-height:205px;gap:10px;margin:20px 0 0;overflow-x:auto}
.d21-col{min-width:40px;display:flex;flex-direction:column;gap:6px;align-items:center;text-align:center}
.d21-col>span{font-size:.7rem;color:#6b7889;white-space:nowrap}
.d21-track{height:146px;width:100%;display:flex;align-items:end;background:#f4f6f8;border-radius:4px;overflow:hidden}
.d21-bar{width:100%;background:#354f70;border-radius:4px 4px 0 0;min-height:0}
.d21-col small{font-weight:650;color:#4c6078}
.d21-panel summary{font-weight:720;font-size:1rem;cursor:pointer;list-style-position:outside}
.d21-panel summary small{font-weight:450;color:#768294;margin-left:9px}
.d21-panel .d21-inner{padding-top:16px}
.d21-metrics{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.d21-metrics p{margin:0;padding:12px 14px;background:#f7f8fa;border-radius:6px;display:flex;flex-direction:column;gap:5px}
.d21-metrics span{color:#627285;font-size:.82rem}.d21-metrics strong{color:#26394d;font-size:1.15rem}
.d21 a{color:#234d7b;text-decoration:underline;text-underline-offset:3px}
.d21-scroll{overflow-x:auto}.d21 table{width:100%;border-collapse:collapse;font-size:.85rem;min-width:660px}
.d21 th,.d21 td{padding:10px 11px;text-align:left;border-bottom:1px solid #e7ebef;white-space:nowrap}
.d21 thead{background:#f3f5f7}.d21 th{color:#36495f;font-weight:690}.d21 td{color:#33455a}
.d21 th small{display:block;color:#748196;font-weight:400}
@media(max-width:1150px){.d21-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.d21-grid-secondary{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:700px){.d21-header{flex-direction:column;align-items:stretch}.d21-grid,.d21-grid-secondary,.d21-metrics{grid-template-columns:1fr}.d21-panel{padding:14px}.d21-chart{gap:5px}.d21-panel-head{flex-direction:column}.d21-stat{text-align:left}}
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
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*', 'performance021k.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a>
            <a href="{{ route('performance021k.index') }}" @if(request()->routeIs('performance021k.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Performance des commerciaux</span></a>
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

### FILE: tests/Unit/PilotageDirection021LUnitTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\IndicateursDirection021L as I;
use PHPUnit\Framework\TestCase;

final class PilotageDirection021LUnitTest extends TestCase
{
    private function fichier(string $p): string
    {
        return (string)file_get_contents(dirname(__DIR__,2).'/'.$p);
    }

    public function test_calcul_exact_pour_le_stock_et_les_totaux(): void
    {
        self::assertSame('123456789012.35',I::ajouter('123456789012.34','0.01'));
        self::assertSame('22.50',I::produit('1.50','15.00'));
        self::assertSame('0.00',I::somme([], 'ht'));
    }

    public function test_variation_non_definie_lorsque_annee_precedente_est_nulle(): void
    {
        self::assertNull(I::variation('9000.00','0.00'));
        self::assertSame(25.0,I::variation('125.00','100.00'));
        self::assertSame(-50.0,I::variation('50.00','100.00'));
    }

    public function test_graphique_vide_et_zero_sont_sans_erreur_max(): void
    {
        self::assertSame(1.0,I::maximum([]));
        self::assertSame(1.0,I::maximum([['ht'=>'0.00']]));
        self::assertSame(125.0,I::maximum([['ht'=>'125.00'],['ht'=>'0.00']]));
    }

    public function test_somme_holding_par_societe_sans_changer_les_unites(): void
    {
        $base=[
            'facture_ht'=>'100.00','encaisse_credite'=>'80.00','decaisse_ttc'=>'20.00',
            'impaye_echu'=>'5.00','total_du'=>'9.00','resultat_provisoire'=>'30.00',
            'production_validee_ht'=>'70.00','recurrent_expose_mensuel'=>'6.00',
            'stock_valeur_indicative'=>'12.00','materiel_installe'=>'2.00',
            'resiliations'=>2,'dossiers_restitution'=>1,'articles_alerte'=>1,'tickets_ouverts'=>2,
            'proformas_non_attribuees'=>1,
        ];
        $res=I::consolidation([$base,$base]);
        self::assertSame('200.00',$res['facture_ht']);
        self::assertSame('160.00',$res['encaisse_credite']);
        self::assertSame('4.00',$res['materiel_installe']);
        self::assertSame(4,$res['resiliations']);
        self::assertSame(2,$res['dossiers_restitution']);
        self::assertSame('0.00',I::consolidation([])['facture_ht']);
    }

    public function test_acces_et_routes_n_autorisent_aucune_mutation(): void
    {
        $routes=$this->fichier('routes/web.php');
        self::assertStringContainsString("Route::get('/direction/pilotage'",$routes);
        self::assertStringContainsString("Route::get('/direction/groupe'",$routes);
        self::assertStringNotContainsString("Route::post('/direction/",$routes);
        $access=$this->fichier('app/Support/AccesDirection021L.php');
        self::assertStringContainsString("->where('role','direction')",$access);
        self::assertStringContainsString("['lecture','complet']",$access);
        $controller=$this->fichier('app/Http/Controllers/PilotageDirection021LController.php');
        self::assertStringContainsString('Acces::groupe',$controller);
        self::assertStringContainsString('Acces::societe',$controller);
    }

    public function test_ecrans_explicitent_les_distinctions_financieres_et_les_retours(): void
    {
        $vue=$this->fichier('resources/views/direction021l/index.blade.php');
        $groupe=$this->fichier('resources/views/direction021l/groupe.blade.php');
        self::assertStringContainsString('provisoire',$vue);
        self::assertStringContainsString('un retour physique',$vue);
        self::assertStringContainsString('non consolidée comptablement',$groupe);
        self::assertStringContainsString('<details',$vue);
        self::assertStringContainsString('<details',$groupe);
    }
}
```

### FILE: tests/Feature/PilotageDirection021LFeatureTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\PilotageDirection021L;
use App\Support\AccesDirection021L;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PilotageDirection021LFeatureTest extends TestCase
{
    /** @var int[] */
    private array $societes=[];

    protected function setUp(): void
    {
        parent::setUp();
        $cfg=DB::connection()->getConfig();
        if (config('app.env')!=='testing' || ($cfg['driver']??'')!=='mysql'
            || ($cfg['database']??'')!=='fortitude_test'
            || ($cfg['username']??'')!=='fortitude_test_user'
            || (int)($cfg['port']??0)!==3307
            || DB::selectOne('SELECT DATABASE() AS name')->name!=='fortitude_test') {
            throw new \LogicException('ARRÊT : suite 021-L réservée à fortitude_test / fortitude_test_user / port 3307.');
        }
        foreach (['societes','factures','encaissements','proformas',
            'ecritures_resultat_021h','decaissements_021f','mouvements_stock','dossiers_resiliation_021j',
            'objectifs_commerciaux_021k','tickets_services'] as $table) {
            if (!Schema::hasTable($table)) { throw new \LogicException('Migration de test manquante : '.$table); }
        }
        // La vue de recouvrement est une vue SQL : Schema::hasTable peut ne pas la référencer.
        DB::table('v_recouvrement_clients')->limit(1)->get();
        DB::beginTransaction();
        for($id=254;$id>=210 && count($this->societes)<2;$id--) {
            if(!DB::table('societes')->where('id',$id)->exists()) {
                DB::table('societes')->insert(['id'=>$id,'code'=>'D21L'.$id,'nom'=>'Société fictive 021L '.$id,'actif'=>1]);
                $this->societes[]=$id;
            }
        }
        if(count($this->societes)<2){throw new \LogicException('Deux ID temporaires de société sont nécessaires.');}
    }

    protected function tearDown(): void
    {
        while(DB::transactionLevel()>0){DB::rollBack();}
        parent::tearDown();
    }

    private function client(int $societe): int
    {
        return (int) DB::table('clients')->insertGetId([
            'societe_id'=>$societe,'code'=>'D21L'.substr(bin2hex(random_bytes(3)),0,6),
            'nom'=>'Client fictif 021L',
        ]);
    }

    public function test_perimetre_deux_societes_et_flux_sans_melange(): void
    {
        [$a,$b]=$this->societes;
        $ca=$this->client($a);
        $cb=$this->client($b);
        DB::table('factures')->insert([
            ['societe_id'=>$a,'numero'=>'D21LA'.bin2hex(random_bytes(3)),
                'client_id'=>$ca,'date_facture'=>'2026-04-15','montant_ht'=>'123.00','tva'=>'24.60','origine'=>'facture'],
            ['societe_id'=>$b,'numero'=>'D21LB'.bin2hex(random_bytes(3)),
                'client_id'=>$cb,'date_facture'=>'2026-04-15','montant_ht'=>'456.00','tva'=>'91.20','origine'=>'facture'],
        ]);
        DB::table('encaissements')->insert([
            ['societe_id'=>$a,'date_encaissement'=>'2026-04-20','montant'=>'100.00','statut'=>'credite'],
            ['societe_id'=>$b,'date_encaissement'=>'2026-04-20','montant'=>'200.00','statut'=>'credite'],
        ]);
        $service=app(PilotageDirection021L::class);
        $ra=$service->lire($a,2026);
        $rb=$service->lire($b,2026);
        self::assertSame('123.00',$ra['facture_ht']);
        self::assertSame('456.00',$rb['facture_ht']);
        self::assertSame('100.00',$ra['encaisse_credite']);
        self::assertSame('200.00',$rb['encaisse_credite']);
        self::assertCount(12,$ra['mois']);
        self::assertSame('123.00',$ra['mois'][3]['ht']);
    }

    public function test_societe_sans_ligne_a_des_zero_et_un_graphique_complet(): void
    {
        $rapport=app(PilotageDirection021L::class)->lire($this->societes[0],2025);
        self::assertSame('0.00',$rapport['facture_ht']);
        self::assertCount(12,$rapport['mois']);
        self::assertSame(0,$rapport['resiliations']);
        self::assertSame('0.00',$rapport['materiel_installe']);
    }

    public function test_vue_blade_compile_et_droits_groupe_sans_ecriture(): void
    {
        self::assertNotEmpty(Blade::compileString('@if(true)<p>OK</p>@endif'));
        $u=new User();$u->actif=1;$u->acces_groupe='lecture';
        self::assertTrue(AccesDirection021L::groupe($u));
        $u->acces_groupe='aucun';
        self::assertFalse(AccesDirection021L::groupe($u));
        self::assertSame('direction021l.index',app('router')->getRoutes()->getByName('direction021l.index')->getName());
    }
}
```

### FILE: phpunit.fortitude021l.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites><testsuite name="Fortitude 021-L — Pilotage direction et Holding">
        <file>tests/Unit/PilotageDirection021LUnitTest.php</file>
        <file>tests/Feature/PilotageDirection021LFeatureTest.php</file>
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

