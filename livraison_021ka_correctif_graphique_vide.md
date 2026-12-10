# FORTITUDE — LIVRAISON 021K-A : GRAPHIQUE COMMERCIAL SANS DONNÉES

**Objet :** corriger le `TypeError: max() ... int given` dans `/commercial/performance` quand aucune proforma n'est validée sur la période.
**Périmètre :** la vue Blade et un test unitaire de régression. Aucun changement des agrégations commerciales, des permissions, des migrations ou de MySQL.
**Prérequis :** livraison 021-K appliquée.

### FILE: resources/views/commercial021k/index.blade.php | MODE: replace
```blade
@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021k.css') }}?v=1">
<main class="k21">
    <header class="k21-header"><div><p class="k21-eyebrow">PILOTAGE COMMERCIAL · SOCIÉTÉ ACTIVE</p>
        <h1>Objectifs et performance des commerciaux</h1>
        <p>Activités, propositions validées, contrats démarrés et résiliations. Données attribuées uniquement quand une référence fiable existe.</p>
    </div><a class="k21-link" href="{{ route('commercial.index') }}">Ouvrir le CRM</a></header>
    @if(session('succes'))<p class="k21-ok" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="k21-errors" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form class="k21-filters" method="get" action="{{ route('performance021k.index') }}">
        <label>Du (mois) <input type="month" name="du" value="{{ $du }}" required></label>
        <label>Au (mois) <input type="month" name="au" value="{{ $au }}" required></label>
        <label>Agence des documents <select name="agence"><option value="">Toutes les agences</option>
            @foreach($agences as $a)<option value="{{ $a->id }}" @selected($agence===$a->id)>{{ $a->nom }}</option>@endforeach
        </select></label>
        <button>Actualiser</button>
    </form>
    <section class="k21-cards" aria-label="Synthèse commerciale">
        <article class="k21-card"><span>Production validée attribuée (HT)</span><strong>{{ number_format((float)$bilan['total_attribue'],0,',',' ') }} Ar</strong><small>Proformas validées sur la période</small></article>
        <article class="k21-card"><span>Commerciaux suivis</span><strong>{{ count($bilan['rows']) }}</strong><small>Actifs et inactifs conservés</small></article>
        <article class="k21-card"><span>Résiliations attribuées</span><strong>{{ array_sum(array_map(static fn($r) => $r->resiliations, $bilan['rows'])) }}</strong><small>Résiliations confirmées par date d'effet</small></article>
        <article class="k21-card"><span>Revenu récurrent exposé / mois</span><strong>{{ number_format((float)$bilan['recurrent_perdu'],0,',',' ') }} Ar</strong><small>Équivalent mensuel HT estimé, pas une perte encaissée</small></article>
    </section>
    <section class="k21-panel"><h2>Évolution des proformas validées (HT)</h2>
        <p class="k21-muted">Tous les documents de la société, y compris ceux sans commercial attribué ; période {{ $du }} → {{ $au }}.</p>
        @php
            $maxMois = max(array_merge([1.0], array_map(static fn($x) => (float) $x['montant'], $bilan['months'])));
        @endphp
        <div class="k21-chart" role="img" aria-label="Répartition mensuelle des proformas validées, incluant les éléments non attribués">
        @forelse($bilan['months'] as $m)
            <div class="k21-column" title="{{ $m['label'] }} : {{ number_format((float)$m['montant'],0,',',' ') }} Ar">
                <span>{{ number_format((float)$m['montant'],0,',',' ') }}</span>
                <div class="k21-bar-space"><div class="k21-bar" style="height: {{ max(2,round((float)$m['montant']/$maxMois*100)) }}%"></div></div>
                <small>{{ $m['label'] }}</small>
            </div>
        @empty<p>Aucune proforma validée sur cette période.</p>@endforelse
        </div>
    </section>
    <section class="k21-panel"><h2>Tableau de performance par commercial</h2><p class="k21-muted">Les objectifs sont la somme des mois sélectionnés. « — » signifie qu'aucun objectif chiffré n'a été saisi.</p>
        <div class="k21-scroll"><table><thead><tr><th>Commercial</th><th>Proformas validées</th><th>Production HT</th><th>Objectif HT</th><th>Réalisation</th><th>Prospects attribués</th><th>Visites</th><th>Contrats démarrés</th><th>Résiliations</th></tr></thead><tbody>
        @forelse($bilan['rows'] as $r)
        <tr><th scope="row">{{ $r->nom }} @unless($r->actif)<small>(inactif)</small>@endunless</th>
            <td>{{ $r->proformas }}</td><td>{{ number_format((float)$r->proformas_ht,0,',',' ') }}</td>
            <td>{{ $r->objectif_ht==='0.00' ? '—' : number_format((float)$r->objectif_ht,0,',',' ') }}</td>
            <td>{{ $r->taux_objectif===null ? '—' : number_format($r->taux_objectif,1,',',' ').' %' }}</td>
            <td>{{ $r->prospects }}</td><td>{{ $r->visites }} <small>/ {{ $r->objectif_visites ?: '—' }}</small></td>
            <td>{{ $r->contrats }} <small>/ {{ $r->objectif_contrats ?: '—' }}</small></td><td>{{ $r->resiliations }}</td>
        </tr>
        @empty<tr><td colspan="9">Aucun commercial enregistré pour cette société.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <details class="k21-panel"><summary>Statistiques complémentaires <small>Devis, taux, impact contractuel</small></summary>
        <div class="k21-inner k21-scroll"><table><thead><tr><th>Commercial</th><th>Devis datés</th><th>Devis actuellement validés</th><th>Taux devis validés</th><th>Prospects convertis</th><th>Conversion de cohorte</th><th>Équiv. mensuel résilié HT</th></tr></thead><tbody>
        @foreach($bilan['rows'] as $r)<tr><th scope="row">{{ $r->nom }}</th><td>{{ $r->devis }}</td><td>{{ $r->devis_valides }}</td><td>{{ $r->taux_devis===null ? '—' : number_format($r->taux_devis,1,',',' ').' %' }}</td><td>{{ $r->prospects_convertis }}</td><td>{{ $r->taux_conversion===null ? '—' : number_format($r->taux_conversion,1,',',' ').' %' }}</td><td>{{ number_format((float)$r->recurrent_perdu,0,',',' ') }}</td></tr>@endforeach
        </tbody></table></div>
    </details>
    <details class="k21-panel"><summary>Documents à attribuer <small>Contrôle de qualité des données</small></summary>
        <div class="k21-inner"><p>Ces volumes sont exclus des classements individuels ; les proformas concernées restent incluses dans le graphique global.</p>
            <div class="k21-cards k21-missing">@foreach($bilan['non_attribues'] as $type=>$nombre)<div class="k21-mini"><strong>{{ $nombre }}</strong><span>{{ ucfirst($type) }} non attribués</span></div>@endforeach</div>
        </div>
    </details>
    @if($peutAdministrer)
    <details class="k21-panel" @if($errors->any()) open @endif><summary>Administration des performances <small>Réservée à la direction</small></summary>
        <div class="k21-inner k21-admin">
            <form method="post" action="{{ route('performance021k.commercial') }}">@csrf<h3>Ajouter un commercial</h3><label>Nom <input name="nom" maxlength="100" required value="{{ old('nom') }}"></label><button>Ajouter</button></form>
            <form method="post" action="{{ route('performance021k.objectif') }}">@csrf<h3>Fixer un objectif mensuel</h3>
                <label>Commercial <select name="commercial_id" required><option value="">Sélectionner</option>@foreach($commerciaux as $c)@if($c->actif)<option value="{{ $c->id }}">{{ $c->nom }}</option>@endif @endforeach</select></label>
                <label>Mois <input type="month" name="periode" value="{{ old('periode',now()->format('Y-m')) }}" required></label>
                <label>Objectif proformas validées HT (Ar) <input type="number" min="0" step="0.01" name="objectif_proformas_ht" required value="{{ old('objectif_proformas_ht','0') }}"></label>
                <label>Objectif contrats démarrés <input type="number" min="0" name="objectif_contrats" required value="{{ old('objectif_contrats','0') }}"></label>
                <label>Objectif visites documentées <input type="number" min="0" name="objectif_visites" required value="{{ old('objectif_visites','0') }}"></label><button>Enregistrer l'objectif</button>
            </form>
            <form method="post" action="{{ route('performance021k.attribution') }}">@csrf<h3>Attribuer un document existant</h3>
                <p class="k21-muted">Utiliser l'identifiant de la fiche dans Fortitude. Les devis ou proformas déjà attribués en V2 ne peuvent pas être transférés depuis ce formulaire.</p>
                <label>Document <select name="source_type" required>@foreach(['prospect'=>'Prospect','opportunite'=>'Opportunité','devis'=>'Devis','proforma'=>'Proforma','contrat'=>'Contrat'] as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</select></label>
                <label>ID du document <input type="number" min="1" name="source_id" required></label>
                <label>Commercial <select name="commercial_id" required><option value="">Sélectionner</option>@foreach($commerciaux as $c)@if($c->actif)<option value="{{ $c->id }}">{{ $c->nom }}</option>@endif @endforeach</select></label>
                <button>Enregistrer l'attribution</button>
            </form>
        </div>
    </details>
    <details class="k21-panel"><summary>Historique des modifications <small>20 dernières actions, toutes périodes</small></summary>
        <div class="k21-inner k21-scroll"><table><thead><tr><th>Date</th><th>Action</th><th>Objet</th><th>ID</th><th>Utilisateur</th></tr></thead><tbody>
        @forelse($journal as $h)<tr><td>{{ $h->created_at }}</td><td>{{ $h->action }}</td><td>{{ $h->objet_type }}</td><td>{{ $h->objet_id }}</td><td>{{ $h->created_by ?? 'Système' }}</td></tr>
        @empty<tr><td colspan="5">Aucune modification enregistrée.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    @endif
    <details class="k21-panel"><summary>Définitions des indicateurs <small>Contrôle d'interprétation</small></summary><div class="k21-inner">
        <p><strong>Production HT :</strong> somme des quatre montants HT des proformas datées de validation dans la période, attribuées à un commercial. Ne pas additionner à nouveau les contrats correspondants.</p>
        <p><strong>Contrats démarrés :</strong> contrats dont la date de début est dans la période. Cela ne certifie ni une signature sur cette période ni une facture encaissée.</p>
        <p><strong>Devis validés :</strong> état actuel des devis datés de la période, non la date historique d'acceptation.</p>
        <p><strong>Conversion de cohorte :</strong> prospects créés sur la période et attribués, reliés par une opportunité à un contrat non brouillon à la date de consultation. Les contrats non reliés ne sont pas inventés.</p>
        <p><strong>Visites :</strong> activités CRM de type visite, attribuées au responsable de l'opportunité ou du prospect.</p>
        <p><strong>Résiliations :</strong> demandes confirmées dont la date d'effet est dans la période ; le revenu mensuel perdu est une estimation contractuelle.</p>
        <p><strong>CA facturé / encaissé par commercial :</strong> non affiché sans une affectation de facture traçable. Le chiffre d'affaires HT des proformas ne doit pas être présenté comme un encaissement.</p>
        <p><strong>Agence :</strong> agence de la proforma, du devis ou du client selon la source. Les documents sans agence fiable sont exclus d'un filtre d'agence.</p>
    </div></details>
</main>
@endsection
```

### FILE: tests/Unit/PerformanceCommerciale021KUnitTest.php | MODE: replace
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Support\IndicateursCommerciaux021K as I;
use PHPUnit\Framework\TestCase;

final class PerformanceCommerciale021KUnitTest extends TestCase
{
    private function lire(string $chemin): string { return (string)file_get_contents(dirname(__DIR__,2).'/'.$chemin); }

    public function test_calculs_ht_precis_et_arrondi(): void
    {
        self::assertSame('100000.01',I::somme('99999.99','0.02'));
        self::assertSame('33.33',I::equivalenceMensuelle('100.00','trimestriel'));
        self::assertSame('120.00',I::equivalenceMensuelle('120.00','mensuel'));
        self::assertSame('10.00',I::equivalenceMensuelle('120.00','annuel'));
    }

    public function test_taux_sans_objectif_ne_se_presente_pas_comme_zero(): void
    {
        self::assertNull(I::pourcentage('5','0'));
        self::assertSame(80.0,I::pourcentage('800','1000'));
        self::assertSame(125.0,I::pourcentage('1250','1000'));
    }

    public function test_periodes_inclusives_et_24_mois(): void
    {
        self::assertSame(['2026-01-01','2026-03-31'],I::dates('2026-01','2026-03'));
        self::assertSame(['2025-01-01','2026-12-31'],I::dates('2025-01','2026-12'));
        $this->expectException(\InvalidArgumentException::class);
        I::dates('2024-01','2026-12');
    }

    public function test_isolation_de_la_societe_et_source_attribuee(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString("->where('societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('p.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('ct.societe_id',\$societe)",$s);
        self::assertStringContainsString("->where('r.societe_id',\$societe)",$s);
        self::assertStringContainsString('verifierCommercial',$s);
    }

    public function test_comptage_sans_double_comptabilisation_du_contrat(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString('p.vente_ht+p.location_ht+p.ponctuels_ht+p.dispositif_humain_ht',$s);
        self::assertStringNotContainsString('SUM(ct.montant_ht_previsionnel)',$s);
        self::assertStringContainsString('contratVendeur',$s);
    }

    public function test_resiliations_uniquement_validees(): void
    {
        $s=$this->lire('app/Services/PerformanceCommerciale021K.php');
        self::assertStringContainsString("->where('r.nature','resiliation')",$s);
        self::assertStringContainsString("->whereIn('r.statut',['validee','cloturee'])",$s);
        self::assertStringContainsString("->whereBetween('r.date_effet'",$s);
    }

    public function test_permissions_ecriture_direction_seulement(): void
    {
        $s=$this->lire('app/Support/AccesPerformance021K.php');
        self::assertStringContainsString("$".'user->acces_groupe === \'lecture\'',$s);
        self::assertStringContainsString("->where('role','direction')",$s);
        self::assertStringContainsString('AccesCommercial::voir',$s);
    }

    public function test_migration_additive_et_unicite(): void
    {
        $s=$this->lire('database/migrations/2026_11_01_022100_create_pilotage_commercial_021k.php');
        self::assertStringContainsString("Schema::create('objectifs_commerciaux_021k'",$s);
        self::assertStringContainsString("Schema::create('affectations_commerciales_021k'",$s);
        self::assertStringContainsString("Schema::create('journal_performance_021k'",$s);
        self::assertStringContainsString('uq_021k_objectif',$s);
        self::assertStringContainsString('uq_021k_attribution_source',$s);
        self::assertStringNotContainsString("Schema::table('proformas'",$s);
    }

    public function test_graphique_mensuel_supporte_les_periodes_sans_proforma(): void
    {
        $vue = $this->lire('resources/views/commercial021k/index.blade.php');
        self::assertStringContainsString('max(array_merge([1.0], array_map(', $vue);
        self::assertStringNotContainsString('max(1, ...array_map(', $vue);

        $maximum = static function (array $mois): float {
            return max(array_merge([1.0], array_map(
                static fn(array $item): float => (float) $item['montant'], $mois
            )));
        };

        self::assertSame(1.0, $maximum([]));
        self::assertSame(1.0, $maximum([['montant' => '0.00']]));
        self::assertSame(12500.0, $maximum([['montant' => '12500.00']]));
        self::assertSame(25000.0, $maximum([
            ['montant' => '12500.00'], ['montant' => '25000.00'], ['montant' => '0.00'],
        ]));
    }

    public function test_vues_sans_rubans_ni_obligation_javascript(): void
    {
        $v=$this->lire('resources/views/commercial021k/index.blade.php');
        $css=$this->lire('public/css/fortitude021k.css');
        self::assertSame(1,substr_count($v,'@section('));
        self::assertSame(1,substr_count($v,'@endsection'));
        self::assertStringContainsString('<details',$v);
        self::assertStringNotContainsString('border-left:5px',$css);
        self::assertStringContainsString('maxMois',$v);
    }
}
```

