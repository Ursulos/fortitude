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
