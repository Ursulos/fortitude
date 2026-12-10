@extends('layouts.app')
@section('content')
@php
    // Même société active que le layout ; aucune identité issue de la requête HTTP.
    $societeAccueil019d = \Illuminate\Support\Facades\DB::table('societes')
        ->where('id', \App\Support\SocieteActive::id(auth()->user()))
        ->where('actif', 1)->first(['nom', 'code']);
    $themeAccueil019d = \App\Support\ThemeSociete019B::pour($societeAccueil019d);
    $profilAccueil019d = \App\Support\AccueilMetier019D::pour($themeAccueil019d['key']);
@endphp

<section class="overview-hero-019d" aria-labelledby="titre-accueil-019d">
    <div class="overview-hero-copy-019d">
        <p class="eyebrow-019d">{{ $profilAccueil019d['sur_titre'] }} <span aria-hidden="true">/</span> {{ $annee }}</p>
        <h1 id="titre-accueil-019d">{{ $profilAccueil019d['titre'] }}</h1>
        <p>{{ $profilAccueil019d['description'] }}</p>
        <span class="overview-company-019d">Société active : <strong>{{ $themeAccueil019d['nom'] }}</strong></span>
    </div>
</section>

<section class="dashboard-kpis-019d" aria-label="Indicateurs de la société active">
    <article class="kpi-card-019d">
        <span class="kpi-icon-019d">@include('layouts.icon019b', ['name' => 'clients'])</span>
        <div class="kpi-copy-019d"><span>Clients</span><strong>{{ number_format($clients, 0, ',', ' ') }}</strong><small>Portefeuille de la société active</small></div>
    </article>
    @if($indicateurs !== null)
        <article class="kpi-card-019d">
            <span class="kpi-icon-019d">@include('layouts.icon019b', ['name' => 'invoice'])</span>
            <div class="kpi-copy-019d"><span>Facturé TTC {{ $annee }}</span><strong class="kpi-money-019d">{{ \App\Support\Montant::afficher($indicateurs['facture_ttc']) }}</strong><small>Hors reprises de solde</small></div>
        </article>
        <article class="kpi-card-019d">
            <span class="kpi-icon-019d">@include('layouts.icon019b', ['name' => 'wallet'])</span>
            <div class="kpi-copy-019d"><span>Encaissements {{ $annee }}</span><strong class="kpi-money-019d">{{ \App\Support\Montant::afficher($indicateurs['encaisse']) }}</strong><small>Hors rejets</small></div>
        </article>
        <article class="kpi-card-019d kpi-caution-019d">
            <span class="kpi-icon-019d">@include('layouts.icon019b', ['name' => 'alert'])</span>
            <div class="kpi-copy-019d"><span>Factures en retard</span><strong class="kpi-money-019d">{{ \App\Support\Montant::afficher($indicateurs['retard']) }}</strong><small>Solde positif, toutes années</small></div>
        </article>
    @else
        <article class="kpi-card-019d kpi-restricted-019d">
            <span class="kpi-icon-019d">@include('layouts.icon019b', ['name' => 'shield'])</span>
            <div class="kpi-copy-019d"><span>Données financières</span><strong>Accès limité</strong><small>Selon les droits de votre profil</small></div>
        </article>
    @endif
</section>

<section class="dashboard-workspace-019d" aria-label="Espace de travail">
    <div class="workspace-panel-019d">
        <div class="workspace-heading-019d">
            <div>
                <p class="eyebrow-019d">Navigation</p>
                <h2>Accès métier</h2>
            </div>
            <span class="workspace-hint-019d">Selon vos autorisations</span>
        </div>
        <div class="workspace-links-019d">
            @foreach($profilAccueil019d['raccourcis'] as $raccourci)
                @can('viewAny', $raccourci['modele'])
                    <a class="workspace-link-019d" href="{{ route($raccourci['route']) }}">
                        <span class="workspace-link-icon-019d">@include('layouts.icon019b', ['name' => $raccourci['icone']])</span>
                        <span class="workspace-link-copy-019d"><strong>{{ $raccourci['label'] }}</strong><small>{{ $raccourci['sous_titre'] }}</small></span>
                        <span class="workspace-link-chevron-019d" aria-hidden="true">›</span>
                    </a>
                @endcan
            @endforeach
        </div>
    </div>
    <details class="workspace-aside-019d ft-accordion-020h" aria-labelledby="titre-reperes-019d">
        <summary class="ft-accordion-summary-020h"><span id="titre-reperes-019d">Votre environnement</span></summary>
        <div class="ft-accordion-body-020h">
        <dl>
            <div><dt>Société active</dt><dd>{{ $themeAccueil019d['nom'] }}</dd></div>
            <div><dt>Période de suivi</dt><dd>{{ $annee }}</dd></div>
            <div><dt>Unité monétaire</dt><dd>Ariary (MGA)</dd></div>
            <div><dt>Accès groupe</dt><dd>{{ auth()->user()->acces_groupe === 'lecture' ? 'Lecture seule' : (auth()->user()->acces_groupe === 'complet' ? 'Complet' : 'Aucun') }}</dd></div>
        </dl>
        <p class="workspace-aside-note-019d">Les données affichées concernent la société active. Les modules et actions restent soumis à vos permissions.</p>
        </div>
    </details>
</section>

@if($indicateurs !== null)
@php
    $serieDashboard020j = \App\Support\Graphiques020J::mensuelSociete(auth()->user(), $annee);
    $tracesFactures020j = array_map(static fn ($m) => [
        'label' => sprintf('%02d', $m['mois']),
        'values' => [$m['facture_n'], $m['facture_n1']],
    ], $serieDashboard020j);
    $tracesEncaisse020j = array_map(static fn ($m) => [
        'label' => sprintf('%02d', $m['mois']),
        'values' => [$m['encaisse_n'], $m['encaisse_n1']],
    ], $serieDashboard020j);
@endphp
<section class="ft-chart-card-020j" aria-labelledby="titre-factures-020j">
    <div class="ft-chart-head-020j">
        <div><h2 id="titre-factures-020j">Évolution de la facturation</h2><p>Facturé TTC hors reprises · comparaison mensuelle {{ $annee }} / {{ $annee - 1 }}</p></div>
        <span class="ft-chart-unit-020j">MGA</span>
    </div>
    <div class="ft-chart-020j" data-ft-chart-type="line" data-ft-chart-title="Facturé TTC par mois"
         data-ft-chart-labels="{{ json_encode([(string) $annee, (string) ($annee - 1)], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
         data-ft-chart-series="{{ json_encode($tracesFactures020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
        <p>Graphique indisponible sans JavaScript. Les données exactes sont consultables ci-dessous.</p>
    </div>
    <details class="ft-chart-table-toggle-020j">
        <summary>Voir les montants mensuels détaillés</summary>
        <div class="table-scroll"><table>
            <thead><tr><th>Mois</th><th class="money">Facturé {{ $annee }}</th><th class="money">Facturé {{ $annee - 1 }}</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Encaissé {{ $annee - 1 }}</th></tr></thead>
            <tbody>@foreach($serieDashboard020j as $m)
                <tr><td>{{ sprintf('%02d', $m['mois']) }}</td>
                    <td class="money">{{ \App\Support\Montant::afficher($m['facture_n']) }}</td>
                    <td class="money">{{ \App\Support\Montant::afficher($m['facture_n1']) }}</td>
                    <td class="money">{{ \App\Support\Montant::afficher($m['encaisse_n']) }}</td>
                    <td class="money">{{ \App\Support\Montant::afficher($m['encaisse_n1']) }}</td></tr>
            @endforeach</tbody>
        </table></div>
    </details>
</section>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Évolution des encaissements</span><small>N / N-1</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Encaissements datés, hors rejets, en MGA.</p>
        <div class="ft-chart-020j" data-ft-chart-type="line" data-ft-chart-title="Encaissements par mois"
             data-ft-chart-labels="{{ json_encode([(string) $annee, (string) ($annee - 1)], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($tracesEncaisse020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Consulter le tableau mensuel ci-dessus pour les montants exacts.</p>
        </div>
    </div>
</details>
@endif

@if($indicateurs !== null)
<details class="dashboard-utility-019d ft-accordion-020h" aria-labelledby="titre-finance-019d">
    <summary class="ft-accordion-summary-020h"><span id="titre-finance-019d">Suivi financier</span></summary>
    <div class="ft-accordion-body-020h"><div class="heading-actions">
        <a class="button-link" href="{{ route('factures.index') }}">Journal des factures</a>
        <a class="button-link" href="{{ route('encaissements.index') }}">Encaissements</a>
        <a class="button-link" href="{{ route('encaissements.a-creer') }}">Factures à créer</a>
        <a class="button-link" href="{{ route('avoirs.index') }}">Avoirs</a>
    </div></div>
</details>
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
<details class="dashboard-utility-019d ft-accordion-020h" aria-labelledby="titre-relances-019d">
    <summary class="ft-accordion-summary-020h"><span id="titre-relances-019d">Recouvrement</span></summary>
    <div class="ft-accordion-body-020h"><div class="heading-actions">
        <a class="button-link" href="{{ route('recouvrement.index') }}">Situation clients</a>
        <a class="button-link" href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">Relances à effectuer</a>
        <a class="button-link" href="{{ route('recouvrement.rapport') }}">Compte rendu journalier</a>
    </div></div>
</details>
@endcan
@endsection
