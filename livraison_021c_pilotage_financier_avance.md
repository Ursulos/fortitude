# Fortitude — Livraison 021-C : Pilotage financier et recouvrement avancés

**Dépendances :** livraisons 021 et correctifs 021-A/021-B validés, 020J-B installé. Référence des fichiers routes/navigation : livraison 021. Le correctif remplace uniquement `routes/web.php` et `resources/views/layouts/navigation019.blade.php` et crée 7 fichiers. Sauvegarder toute personnalisation locale de ces deux fichiers avant application.

**Confidentialité :** aucun contenu, donnée, chiffre, nom de client ou formule copiée du classeur privé dans les fichiers livrés. Toutes les données affichées proviennent exclusivement de la base locale Fortitude au moment de la consultation. Aucune bibliothèque externe ou télémétrie.

**Périmètre :** nouvelle page `/pilotage-financier` en lecture seule sous auth, MFA, contrôle `viewAny` Recouvrement, `SocieteActive` : KPI d'année de facturation hors reprises Sage, portefeuille net et taux de couverture à date, solde échu de toute ancienneté ; comparaison par agence selon l'agence actuelle du client ; Top 20 des débiteurs par total dû avec risque calculé comme dans Recouvrement ; échéances à venir en quatre tranches et pagination des factures ; sections repliables. Pas de changement SQL, de règles comptables V2 ou de données.

**Définitions importantes :** 1) le « taux de couverture du portefeuille » N mesure 1 - solde encore dû des factures émises N / net des mêmes factures, au jour J ; il peut inclure des règlements reçus après N et des avoirs. Ce n'est **pas** le taux de recouvrement des encaissements de N. 2) les impayés et échéances proviennent des vues V2 à date et portent sur toutes les années. 3) ventilation par agence **actuelle du client**, pas historique, faute de rattachement agence figé sur les factures. 4) le Top 20 classe le solde dû total (échu + non échu) ; sa classification de risque n'utilise que l'échu. 5) le classement 0–7 inclut aujourd'hui. 6) les factures sans échéance calculable sont signalées séparément.

**Installation :** `php apply_patch.php livraison_021c_pilotage_financier_avance.md`; `php artisan optimize:clear`; `vendor\bin\phpunit -c phpunit.fortitude021c.xml`; contrôler `/pilotage-financier` sous deux profils/sociétés, et rapprocher les totaux avec les écrans financiers correspondants. **Aucune migration MySQL**. Les 9 tests livrés sont unitaires et structurels, ils ne remplacent pas le contrôle métier de rapprochement sur MySQL réel.

### FILE: app/Support/Indicateurs021C.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

/** Calculs d'affichage uniquement : les soldes restent déterminés par les vues V2. */
final class Indicateurs021C
{
    /** Somme exacte des DECIMAL MySQL, sans conversion monétaire en float. */
    public static function somme(iterable $lignes, string $champ): string
    {
        $total = \Brick\Math\BigDecimal::of('0.00');
        foreach ($lignes as $ligne) {
            $total = $total->plus((string) ($ligne->{$champ} ?? '0'));
        }
        return (string) $total->toScale(2, \Brick\Math\RoundingMode::HALF_UP);
    }

    public static function trancheEcheance(int $jours): string
    {
        if ($jours < 0) { return 'echu'; }
        if ($jours <= 7) { return '0_7'; }
        if ($jours <= 15) { return '8_15'; }
        if ($jours <= 30) { return '16_30'; }
        return 'plus_30';
    }

    public static function tauxCouverture(float $net, float $restant): ?float
    {
        if ($net <= 0) { return null; }
        return min(100.0, max(0.0, 100.0 * ($net - $restant) / $net));
    }

    public static function risque(float $echu, float $trente, float $soixante, float $credit = 0): string
    {
        if ($echu <= 0) { return $credit > 0 ? 'credit_client' : 'a_jour'; }
        if ($soixante > 0 && $soixante * 2 >= $echu) { return 'critique'; }
        if ($soixante > 0) { return 'eleve'; }
        if ($trente > 0) { return 'moyen'; }
        return 'faible';
    }
}
```

### FILE: app/Services/PilotageFinancier021C.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Services;

use App\Support\Indicateurs021C;
use Illuminate\Support\Facades\DB;

/**
 * Pilotage lecture seule de la société active.
 * Flux d'une année : facturation du millésime et règlements/avoirs imputés
 * au portefeuille correspondant, à date (pas les encaissements du calendrier).
 * Stock : créances impayées à la date de consultation, toutes années confondues.
 */
final class PilotageFinancier021C
{
    public function lire(int $societe, int $annee, ?int $agence): array
    {
        $du = sprintf('%04d-01-01', $annee);
        $au = sprintf('%04d-12-31', $annee);
        $date = now()->toDateString();
        $filtrerAgence = static function ($query) use ($agence) {
            return $agence === null ? $query : $query->where('c.agence_id', $agence);
        };

        // Une ligne par client : pas de multiplication des montants en joignant les factures.
        $portefeuille = DB::table('v_factures_calc')
            ->where('societe_id', $societe)->where('origine', 'facture')
            ->whereBetween('date_facture', [$du, $au])
            ->select('societe_id', 'client_id')
            ->selectRaw('COUNT(*) AS nombre_factures')
            ->selectRaw('COALESCE(SUM(ttc),0) AS facturation_ttc')
            ->selectRaw('COALESCE(SUM(ttc - avoirs_facture - credit_global_impute),0) AS facturation_nette')
            ->selectRaw('COALESCE(SUM(GREATEST(reste_net,0)),0) AS restant_cohorte')
            ->groupBy('societe_id', 'client_id');

        $agences = $filtrerAgence(DB::table('clients as c')
            ->leftJoin('agences as a', static function ($j): void {
                $j->on('a.id','=','c.agence_id')->on('a.societe_id','=','c.societe_id');
            })
            ->leftJoin('v_recouvrement_clients as v', static function ($j): void {
                $j->on('v.client_id','=','c.id')->on('v.societe_id','=','c.societe_id');
            })
            ->leftJoinSub($portefeuille, 'p', static function ($j): void {
                $j->on('p.client_id','=','c.id')->on('p.societe_id','=','c.societe_id');
            })
            ->where('c.societe_id', $societe)
            ->groupBy('c.agence_id', 'a.code', 'a.nom')
            ->select(['c.agence_id', 'a.code AS agence_code', 'a.nom AS agence_nom'])
            ->selectRaw('COUNT(c.id) AS nombre_clients')
            ->selectRaw('COALESCE(SUM(p.nombre_factures),0) AS nombre_factures')
            ->selectRaw('COALESCE(SUM(p.facturation_ttc),0) AS facturation_ttc')
            ->selectRaw('COALESCE(SUM(p.facturation_nette),0) AS facturation_nette')
            ->selectRaw('COALESCE(SUM(p.restant_cohorte),0) AS restant_cohorte')
            ->selectRaw('COALESCE(SUM(v.impaye_echu),0) AS impaye_echu')
            ->selectRaw('COALESCE(SUM(v.non_echu),0) AS non_echu')
            ->selectRaw('COALESCE(SUM(v.total_du),0) AS total_du')
            ->selectRaw('COALESCE(SUM(v.tranche_plus_60),0) AS plus_60')
            ->orderBy('a.nom')->get())->map(static function ($r): object {
                $r->taux_couverture = Indicateurs021C::tauxCouverture(
                    (float) $r->facturation_nette, (float) $r->restant_cohorte
                );
                return $r;
            });

        $derniereAction = DB::table('actions_recouvrement')
            ->where('societe_id', $societe)->select('societe_id', 'client_id')
            ->selectRaw('MAX(date_action) AS derniere_action')->groupBy('societe_id','client_id');

        $debiteurs = $filtrerAgence(DB::table('v_recouvrement_clients as v')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id','=','v.client_id')->on('c.societe_id','=','v.societe_id');
            })
            ->leftJoin('recouvrement_dossiers as d', static function ($j): void {
                $j->on('d.client_id','=','v.client_id')->on('d.societe_id','=','v.societe_id');
            })
            ->leftJoinSub($derniereAction,'la',static function ($j): void {
                $j->on('la.client_id','=','v.client_id')->on('la.societe_id','=','v.societe_id');
            })
            ->where('v.societe_id',$societe)->where('v.total_du','>',0)
            ->select(['c.id AS client_id','c.code','c.nom','c.agence_id',
                'v.impaye_echu','v.non_echu','v.total_du','v.tranche_31_60','v.tranche_plus_60',
                'v.credit_client_disponible','d.prochaine_relance','d.promesse_date','la.derniere_action'])
            ->orderByDesc('v.total_du')->orderBy('c.nom')->limit(20)->get())
            ->map(static function ($r): object {
                $r->risque = Indicateurs021C::risque((float) $r->impaye_echu,
                    (float) $r->tranche_31_60, (float) $r->tranche_plus_60,
                    (float) $r->credit_client_disponible);
                return $r;
            });

        // Même définition du non-échu que la vue V2 : reste_net positif, échéance future.
        $facturesAvenir = $filtrerAgence(DB::table('v_factures_calc as f')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id','=','f.client_id')->on('c.societe_id','=','f.societe_id');
            })
            ->where('f.societe_id',$societe)->where('f.reste_net','>',0)
            ->whereNotNull('f.echeance')->where('f.echeance','>=',$date));

        $tranches = (clone $facturesAvenir)
            ->selectRaw("CASE WHEN DATEDIFF(f.echeance,?) <= 7 THEN '0_7' WHEN DATEDIFF(f.echeance,?) <= 15 THEN '8_15' WHEN DATEDIFF(f.echeance,?) <= 30 THEN '16_30' ELSE 'plus_30' END AS horizon", [$date,$date,$date])
            ->selectRaw('COUNT(*) AS nombre, COALESCE(SUM(f.reste_net),0) AS montant')
            ->groupBy('horizon')->get()->keyBy('horizon');

        $factures = (clone $facturesAvenir)
            ->select(['f.id','f.numero','f.date_facture','f.echeance','f.reste_net','f.client_id','c.nom AS client_nom'])
            ->orderBy('f.echeance')->orderBy('f.id')->paginate(15)->withQueryString();

        $sansEcheance = $filtrerAgence(DB::table('v_factures_calc as f')
            ->join('clients as c', static function ($j): void {
                $j->on('c.id','=','f.client_id')->on('c.societe_id','=','f.societe_id');
            })
            ->where('f.societe_id',$societe)->where('f.reste_net','>',0)
            ->whereNull('f.echeance'))->count();

        return compact('agences','debiteurs','tranches','factures','sansEcheance','date');
    }
}
```

### FILE: app/Http/Controllers/PilotageFinancier021CController.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\RecouvrementDossier;
use App\Services\PilotageFinancier021C;
use App\Support\SocieteActive;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class PilotageFinancier021CController extends Controller
{
    public function __invoke(Request $request, PilotageFinancier021C $service): View
    {
        Gate::authorize('viewAny', RecouvrementDossier::class);
        $params = $request->validate([
            'annee'=>['nullable','integer','between:2001,2100'],
            'agence_id'=>['nullable','integer','min:1'],
        ]);
        $societe = SocieteActive::id($request->user());
        $annee = (int) ($params['annee'] ?? now()->year);
        $agence = isset($params['agence_id']) ? (int) $params['agence_id'] : null;
        $listeAgences = DB::table('agences')->where('societe_id',$societe)
            ->orderBy('nom')->get(['id','code','nom']);
        if ($agence !== null && ! $listeAgences->contains('id',$agence)) {
            abort(404);
        }
        $rapport = $service->lire($societe,$annee,$agence);
        return view('pilotage021c.index', compact('rapport','annee','agence','listeAgences'));
    }
}
```

### FILE: resources/views/pilotage021c/index.blade.php | MODE: create
```php
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021c.css') }}?v=1">
<header class="p021c-title">
    <div>
        <p class="p021c-eyebrow">FINANCE / RECOUVREMENT</p>
        <h1>Pilotage financier avancé</h1>
        <p>Une lecture rapide pour décider, les lignes détaillées sur demande.</p>
    </div>
    <a class="p021c-text-link" href="{{ route('recouvrement.index') }}">Ouvrir le recouvrement →</a>
</header>
<form method="get" action="{{ route('pilotage021c.index') }}" class="p021c-filter">
    <label for="p021c-annee">Millésime des factures
        <input type="number" min="2001" max="2100" id="p021c-annee" name="annee" value="{{ $annee }}" required>
    </label>
    <label for="p021c-agence">Agence
        <select id="p021c-agence" name="agence_id">
            <option value="">Toutes les agences</option>
            @foreach($listeAgences as $item)
                <option value="{{ $item->id }}" @selected($agence === (int)$item->id)>{{ $item->nom ?: $item->code }}</option>
            @endforeach
        </select>
    </label>
    <button type="submit">Actualiser</button>
    @if($agence !== null || $annee !== (int)now()->year)
        <a class="p021c-text-link" href="{{ route('pilotage021c.index') }}">Réinitialiser</a>
    @endif
</form>
@php
    $totFacture = \App\Support\Indicateurs021C::somme($rapport['agences'],'facturation_ttc');
    $totNet = \App\Support\Indicateurs021C::somme($rapport['agences'],'facturation_nette');
    $totRestant = \App\Support\Indicateurs021C::somme($rapport['agences'],'restant_cohorte');
    $totEchu = \App\Support\Indicateurs021C::somme($rapport['agences'],'impaye_echu');
    $taux = \App\Support\Indicateurs021C::tauxCouverture($totNet,$totRestant);
    $monnaie = fn ($v) => \App\Support\Montant::afficher((string) $v);
    $tranchesLibelles = ['0_7'=>'Aujourd’hui à J+7','8_15'=>'J+8 à J+15','16_30'=>'J+16 à J+30','plus_30'=>'Au-delà de J+30'];
@endphp
<div class="p021c-kpis">
    <article><span>Facturé TTC · {{ $annee }}</span><strong>{{ $monnaie($totFacture) }}</strong><small>Factures émises pendant le millésime</small></article>
    <article><span>Facturé net · {{ $annee }}</span><strong>{{ $monnaie($totNet) }}</strong><small>Après avoirs imputés et crédits alloués</small></article>
    <article><span>Couverture du portefeuille {{ $annee }}</span><strong>{{ $taux === null ? '—' : number_format($taux,1,',',' ').' %' }}</strong><small>Règlements et crédits constatés à ce jour ; pas un taux d'encaissement du mois</small></article>
    <article><span>Impayés échus · aujourd'hui</span><strong>{{ $monnaie($totEchu) }}</strong><small>Toutes années confondues, hors non-échu</small></article>
</div>
<p class="p021c-note">Deux lectures distinctes : les trois premiers indicateurs concernent les factures émises en {{ $annee }} ; les impayés et les échéances reflètent la situation actuelle, toutes années confondues. L'agence est celle du client à la date de consultation.</p>
<details class="p021c-section">
    <summary><span>Performance par agence</span><small>Facturation, couverture du portefeuille, risque actuel</small></summary>
    <div class="p021c-body">
        <div class="p021c-table-wrap"><table>
            <thead><tr><th>Agence</th><th class="number">Facturé TTC {{ $annee }}</th><th class="number">Part du facturé</th><th class="number">Net {{ $annee }}</th><th class="number">Couverture du portefeuille</th><th class="number">Impayés échus aujourd’hui</th><th class="number">+60 j</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($rapport['agences'] as $ligne)
                <tr>
                    <th scope="row">{{ $ligne->agence_nom ?: 'Sans agence' }}<small>{{ $ligne->agence_code ?: 'Non attribuée' }} · {{ $ligne->nombre_clients }} client(s)</small></th>
                    <td class="number">{{ $monnaie($ligne->facturation_ttc) }}</td>
                    <td class="number">{{ $agence !== null || (float)$totFacture <= 0 ? '—' : number_format(100 * (float)$ligne->facturation_ttc/(float)$totFacture,1,',',' ').' %' }}</td>
                    <td class="number">{{ $monnaie($ligne->facturation_nette) }}</td>
                    <td class="number">{{ $ligne->taux_couverture === null ? '—' : number_format($ligne->taux_couverture,1,',',' ').' %' }}</td>
                    <td class="number">{{ $monnaie($ligne->impaye_echu) }}</td>
                    <td class="number">{{ $monnaie($ligne->plus_60) }}</td>
                    <td>@if($ligne->agence_id)<a href="{{ route('recouvrement.index',['agence_id'=>$ligne->agence_id]) }}">Détails →</a>@else<span class="p021c-muted">Non attribuée</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="8">Aucun client pour les filtres sélectionnés.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <p class="p021c-note">La part du facturé n'est affichée que si toutes les agences sont sélectionnées. La couverture mesure la part nette des factures du millésime qui n'est plus due à ce jour, y compris par avoirs et crédits ; elle n'est pas le ratio des encaissements de la période. Les données sont ventilées selon l'agence actuelle du client.</p>
    </div>
</details>
<details class="p021c-section">
    <summary><span>Top 20 des clients débiteurs</span><small>Classement par montant restant dû, avec niveau de risque</small></summary>
    <div class="p021c-body">
        <div class="p021c-table-wrap"><table>
            <thead><tr><th>Client</th><th class="number">Total dû</th><th class="number">Échu</th><th class="number">Plus de 60 jours</th><th>Risque</th><th>Suivi</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($rapport['debiteurs'] as $client)
                <tr>
                    <th scope="row">{{ $client->nom }}<small>{{ $client->code }}</small></th>
                    <td class="number">{{ $monnaie($client->total_du) }}</td>
                    <td class="number">{{ $monnaie($client->impaye_echu) }}</td>
                    <td class="number">{{ $monnaie($client->tranche_plus_60) }}</td>
                    <td><span class="p021c-risk">{{ str_replace('_',' ',ucfirst($client->risque)) }}</span></td>
                    <td><small>Dernière action : {{ $client->derniere_action ? \Illuminate\Support\Carbon::parse($client->derniere_action)->format('d/m/Y') : '—' }}</small>
                    @if($client->prochaine_relance)<small>Relance : {{ \Illuminate\Support\Carbon::parse($client->prochaine_relance)->format('d/m/Y') }}</small>@endif</td>
                    <td><a href="{{ route('recouvrement.show',$client->client_id) }}">Dossier →</a></td>
                </tr>
            @empty
                <tr><td colspan="7">Aucun solde client à afficher.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
</details>
<details class="p021c-section">
    <summary><span>Factures à échoir</span><small>Échéances à venir, regroupées par horizon</small></summary>
    <div class="p021c-body">
        <div class="p021c-buckets">
            @foreach($tranchesLibelles as $cle=>$libelle)
                @php($stat=$rapport['tranches']->get($cle))
                <article><span>{{ $libelle }}</span><strong>{{ $monnaie($stat->montant ?? 0) }}</strong><small>{{ $stat->nombre ?? 0 }} facture(s)</small></article>
            @endforeach
        </div>
        @if($rapport['sansEcheance'] > 0)
            <p class="p021c-warning">{{ $rapport['sansEcheance'] }} facture(s) avec un solde positif n'ont pas d'échéance calculable : vérifier les délais configurés.</p>
        @endif
        <div class="p021c-table-wrap"><table>
            <thead><tr><th>Échéance</th><th>Facture</th><th>Client</th><th class="number">Reste à payer</th><th>Action</th></tr></thead>
            <tbody>
                @forelse($rapport['factures'] as $facture)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($facture->echeance)->format('d/m/Y') }}</td>
                        <td>{{ $facture->numero }}</td>
                        <td>{{ $facture->client_nom }}</td>
                        <td class="number">{{ $monnaie($facture->reste_net) }}</td>
                        <td><a href="{{ route('recouvrement.show',$facture->client_id) }}">Dossier →</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5">Aucune facture à échoir.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        <div class="p021c-pagination">{{ $rapport['factures']->links() }}</div>
        <p class="p021c-note">Échéances calculées avec les délais de paiement prévus dans la facture ou la société. Les créances déjà échues se trouvent dans « Recouvrement ».</p>
    </div>
</details>
<details class="p021c-section">
    <summary><span>Lire et interpréter ces indicateurs</span><small>Définitions, périmètre, limites</small></summary>
    <div class="p021c-body">
        <p>Le facturé TTC suit la date de facture et exclut les reprises Sage ; les soldes prennent en compte les règlements non rejetés, les avoirs et les crédits imputés.</p>
        <p>Le Top 20 classe les <strong>soldes dus totaux</strong> (échus + non échus). Le risque dépend uniquement du retard échu, avec les mêmes seuils que le module Recouvrement.</p>
        <p>Les tranches d'échéances mesurent les jours restants à compter d'aujourd'hui, sans se limiter à l'année filtrée. Le statut d'une facture peut évoluer au fil du temps.</p>
    </div>
</details>
@endsection
```

### FILE: public/css/fortitude021c.css | MODE: create
```css
/* Fortitude 021-C — cartes neutres, aucune bordure accentuée / ruban décoratif */
.p021c-title{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;margin-bottom:16px;flex-wrap:wrap}
.p021c-title h1{margin:3px 0 5px;font-size:clamp(1.35rem,2.1vw,1.85rem);color:#202b3b}
.p021c-title p{margin:0;color:#566171}.p021c-eyebrow{letter-spacing:.09em;font-size:.71rem;font-weight:700}
.p021c-filter{display:flex;gap:12px;align-items:end;flex-wrap:wrap;margin:0 0 14px;padding:14px;border:1px solid #e6e1da;border-radius:9px;background:#fffefa}
.p021c-filter label{display:grid;gap:5px;font-size:.83rem;color:#4b5665;font-weight:600}
.p021c-filter input,.p021c-filter select{padding:9px 11px;border:1px solid #d6d8db;border-radius:7px;background:#fff;color:#1d2938;min-width:135px}
.p021c-filter button{background:#233044;border:0;color:#fff;border-radius:7px;padding:10px 15px;cursor:pointer}
.p021c-text-link{color:#314761;text-decoration:underline;text-underline-offset:3px;font-size:.87rem}
.p021c-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:12px}
.p021c-kpis article,.p021c-buckets article{border:1px solid #e7e1d9;background:#fffefa;border-radius:9px;padding:15px;display:grid;gap:8px;min-width:0;box-shadow:0 2px 8px rgba(30,38,50,.025)}
.p021c-kpis span,.p021c-buckets span{font-size:.79rem;color:#566171}.p021c-kpis strong,.p021c-buckets strong{font-size:clamp(1.1rem,1.6vw,1.45rem);color:#202b3b;overflow-wrap:anywhere}.p021c-kpis small,.p021c-buckets small{font-size:.74rem;color:#657080}
.p021c-note{color:#66717e;font-size:.8rem;line-height:1.6;margin:10px 0 13px}
.p021c-section{border:1px solid #e7e1d9;background:#fffefa;border-radius:9px;margin:11px 0;overflow:hidden}
.p021c-section>summary{list-style:none;cursor:pointer;display:flex;gap:10px;align-items:center;justify-content:space-between;padding:15px 17px;font-weight:650;color:#223048}
.p021c-section>summary::-webkit-details-marker{display:none}.p021c-section>summary:after{content:'+';font-size:1.2rem;color:#607083;margin-left:8px}.p021c-section[open]>summary:after{content:'−'}
.p021c-section>summary small{font-weight:400;color:#657080;font-size:.75rem;margin-left:auto}
.p021c-body{padding:0 15px 15px;border-top:1px solid #eeece8}
.p021c-table-wrap{overflow-x:auto}.p021c-table-wrap table{border-collapse:collapse;width:100%;min-width:670px;background:transparent;font-size:.83rem}
.p021c-table-wrap th,.p021c-table-wrap td{text-align:left;padding:12px 10px;border-bottom:1px solid #edebe8;vertical-align:top;color:#283447}
.p021c-table-wrap thead th{color:#68717d;font-weight:650;font-size:.75rem;white-space:nowrap}
.p021c-table-wrap tbody th{font-weight:650}.p021c-table-wrap tbody th small,.p021c-table-wrap td small{font-weight:400;display:block;color:#697686;font-size:.73rem;margin-top:4px}
.p021c-table-wrap .number{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.p021c-table-wrap a{color:#375170;text-decoration:underline;text-underline-offset:3px}.p021c-muted{color:#83909c}
.p021c-risk{font-size:.74rem;padding:3px 7px;background:#f1f2f2;border-radius:5px;white-space:nowrap}
.p021c-buckets{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:9px;padding-top:15px}
.p021c-buckets article{padding:12px}.p021c-buckets strong{font-size:1.08rem}.p021c-warning{font-size:.82rem;color:#83552f;margin:12px 0}
.p021c-pagination{margin:14px 0}.p021c-section:focus-within{outline-offset:2px}
@media(max-width:1050px){.p021c-kpis,.p021c-buckets{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:550px){.p021c-kpis,.p021c-buckets{grid-template-columns:1fr}.p021c-section>summary{align-items:flex-start}.p021c-section>summary small{display:none}}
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

### FILE: tests/Unit/PilotageFinancier021CTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Indicateurs021C;
use PHPUnit\Framework\TestCase;

final class PilotageFinancier021CTest extends TestCase
{
    public function test_tranches_echeance_sans_trou(): void
    {
        self::assertSame('echu',Indicateurs021C::trancheEcheance(-1));
        self::assertSame('0_7',Indicateurs021C::trancheEcheance(0));
        self::assertSame('0_7',Indicateurs021C::trancheEcheance(7));
        self::assertSame('8_15',Indicateurs021C::trancheEcheance(8));
        self::assertSame('8_15',Indicateurs021C::trancheEcheance(15));
        self::assertSame('16_30',Indicateurs021C::trancheEcheance(16));
        self::assertSame('16_30',Indicateurs021C::trancheEcheance(30));
        self::assertSame('plus_30',Indicateurs021C::trancheEcheance(31));
    }
    public function test_taux_couverture_avec_denomininateur_nul(): void
    {
        self::assertNull(Indicateurs021C::tauxCouverture(0,0));
        self::assertNull(Indicateurs021C::tauxCouverture(-5,0));
    }
    public function test_taux_couverture_bornes_et_partiel(): void
    {
        self::assertSame(0.0,Indicateurs021C::tauxCouverture(100,100));
        self::assertSame(50.0,Indicateurs021C::tauxCouverture(100,50));
        self::assertSame(100.0,Indicateurs021C::tauxCouverture(100,-30));
        self::assertSame(0.0,Indicateurs021C::tauxCouverture(100,130));
    }
    public function test_risque_reutilise_meme_logique_que_recouvrement(): void
    {
        self::assertSame('a_jour',Indicateurs021C::risque(0,0,0));
        self::assertSame('credit_client',Indicateurs021C::risque(0,0,0,1));
        self::assertSame('faible',Indicateurs021C::risque(100,0,0));
        self::assertSame('moyen',Indicateurs021C::risque(100,20,0));
        self::assertSame('eleve',Indicateurs021C::risque(100,0,30));
        self::assertSame('critique',Indicateurs021C::risque(100,0,50));
    }
    private function source(string $relative): string
    {
        $fichier=dirname(__DIR__,2).'/'.$relative;
        self::assertFileExists($fichier);
        return (string)file_get_contents($fichier);
    }
    public function test_droits_lecture_et_societe_active(): void
    {
        $s=$this->source('app/Http/Controllers/PilotageFinancier021CController.php');
        self::assertStringContainsString("Gate::authorize('viewAny', RecouvrementDossier::class)",$s);
        self::assertStringContainsString('SocieteActive::id($request->user())',$s);

    }
    public function test_service_filtre_chaque_population_sur_societe(): void
    {
        $s=$this->source('app/Services/PilotageFinancier021C.php');
        self::assertStringContainsString("->where('societe_id', $societe)",$s);
        self::assertStringContainsString("->where('c.societe_id', $societe)",$s);
        self::assertStringContainsString("->where('v.societe_id',$societe)",$s);
        self::assertStringContainsString("->where('f.societe_id',$societe)",$s);
        self::assertStringContainsString("->on('c.societe_id','=','f.societe_id')",$s);
    }
    public function test_stocks_separes_des_flux_par_date(): void
    {
        $s=$this->source('app/Services/PilotageFinancier021C.php');
        self::assertStringContainsString("->whereBetween('date_facture', [$du, $au])",$s);
        self::assertStringContainsString("->where('f.echeance','>=',$date)",$s);
        self::assertStringContainsString("->where('v.total_du','>',0)",$s);
    }
    public function test_vue_graphiques_sobres_et_accordeons(): void
    {
        $view=$this->source('resources/views/pilotage021c/index.blade.php');
        self::assertGreaterThanOrEqual(4,substr_count($view,'<details'));
        self::assertStringContainsString('Top 20 des clients débiteurs',$view);
        self::assertStringContainsString('Factures à échoir',$view);
        $css=$this->source('public/css/fortitude021c.css');
        self::assertStringNotContainsString('border-left:4px',$css);
    }
    public function test_navigation_et_route_mfa(): void
    {
        self::assertStringContainsString('pilotage021c.index',$this->source('routes/web.php'));
        self::assertStringContainsString('pilotage021c.index',$this->source('resources/views/layouts/navigation019.blade.php'));
    }
}
```

### FILE: phpunit.fortitude021c.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php" colors="true">
    <testsuites>
        <testsuite name="Fortitude 021-C — pilotage finance">
            <file>tests/Unit/PilotageFinancier021CTest.php</file>
        </testsuite>
    </testsuites>
    <php>
        <env name="APP_ENV" value="testing" force="true"/>
        <env name="DB_CONNECTION" value="mysql" force="true"/>
        <env name="DB_DATABASE" value="fortitude_test" force="true"/>
        <env name="DB_PORT" value="3307" force="true"/>
        <env name="DB_USERNAME" value="fortitude_test_user" force="true"/>
    </php>
</phpunit>
```

