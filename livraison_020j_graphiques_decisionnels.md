# Livraison 020-J — Graphiques décisionnels légers

**Prérequis :** 020-H et 020-I validées (ainsi que 020-G). Ne pas rejouer 020-H ou 020-I après ce correctif : il remplace leurs dernières vues. Si ces trois vues ont été personnalisées localement, fusionner les modifications avant d'appliquer.

**Périmètre :** Holding : graphique facturé N/N-1 visible, contribution par société et balance âgée en accordéons fermés ; tableau de bord société : facturé N/N-1 visible, encaissé N/N-1 en accordéon, tableau chiffré replié accessible. Données réelles uniquement : pas d'API externe, de CDN, de nouvelles tables, de migrations ni de routes. Graphiques SVG locaux rendus à la demande ; 2 requêtes MySQL supplémentaires sur le seul tableau de bord financier autorisé (facturation et encaissements mensuels, filtrés par `societe_id`). Holding réutilise le rapport de consolidation existant sans requêtes supplémentaires.

**Important :** les graphiques constituent une *approximation visuelle* de montants DECIMAL ; les calculs exacts restent côté PHP / MySQL et sont visibles dans les tableaux. La balance âgée décrit la situation au jour J. Les données ne quittent pas le navigateur et aucune requête n'est transmise à un tiers.

**Installation Windows :** copier `livraison_020j_graphiques_decisionnels.md` dans `C:\xampp\htdocs\fortitude` ; exécuter `php apply_patch.php livraison_020j_graphiques_decisionnels.md`, `php artisan optimize:clear`, puis `vendor\bin\phpunit -c phpunit.fortitude020j.xml`. Aucune migration SQL.

### FILE: resources/views/layouts/app.blade.php | MODE: replace
```php
@php
    // La société n'est jamais déduite de l'URL : contrôle d'accès existant.
    $identifiantSociete = \App\Support\SocieteActive::id(auth()->user());
    $societeIdentite = \Illuminate\Support\Facades\DB::table('societes')
        ->where('id', $identifiantSociete)->where('actif', 1)
        ->first(['code', 'nom']);
    $theme019b = \App\Support\ThemeSociete019B::pour($societeIdentite);
@endphp
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="{{ $theme019b['ink'] }}">
    <link rel="manifest" href="/manifest.webmanifest">
    <link rel="icon" href="{{ asset($theme019b['logo']) }}" type="image/svg+xml">
    <title>Fortitude | Gestion du groupe</title>
    <link rel="stylesheet" href="/css/fortitude.css">
    <link rel="stylesheet" href="/css/fortitude019.css">
    <link rel="stylesheet" href="/css/fortitude019b.css">
    <link rel="stylesheet" href="/css/fortitude019c.css">
    <link rel="stylesheet" href="/css/fortitude019d.css?v=1">
    <link rel="stylesheet" href="/css/fortitude020.css?v=1">
    <link rel="stylesheet" href="/css/fortitude020d.css?v=1">
    <link rel="stylesheet" href="/css/fortitude020g.css?v=1">
    <link rel="stylesheet" href="/css/fortitude020h.css?v=1">
    <link rel="stylesheet" href="/css/fortitude020j.css?v=1">
    <script src="/js/fortitude020h.js?v=1" defer></script>
    <script src="/js/fortitude020j.js?v=1" defer></script>
</head>
<body class="fortitude-019b fortitude-019d fortitude-020d theme-{{ $theme019b['key'] }}" style="--brand-accent:{{ $theme019b['accent'] }};--brand-soft:{{ $theme019b['soft'] }};--brand-ink:{{ $theme019b['ink'] }};">
<div class="shell">
    <aside class="sidebar">
        <a class="brand-019b" href="{{ route('tableau-de-bord') }}" aria-label="Accueil Fortitude">
            <span class="brand-word-019b">FORTITUDE<small>PARTNERS LTD</small></span>
        </a>
        <div class="societe-chip-019b" title="Société active">
            <span class="societe-emblem-019b logo-tile-019c">
                <img src="{{ asset($theme019b['logo']) }}" alt="Logo {{ $theme019b['nom'] }}" width="36" height="36">
            </span>
            <span><strong>{{ $theme019b['nom'] }}</strong><small>{{ $theme019b['metier'] }}</small></span>
        </div>
        <nav aria-label="Navigation principale" class="nav-019">
            @include('layouts.navigation019')
        </nav>
    </aside>
    <div class="main">
        <header class="top">
            <div class="top-intro-wrap-019c">
                <div class="top-intro-019b">
                <span class="top-label-019b">Espace de gestion</span>
                <strong>{{ $theme019b['nom'] }}</strong>
                </div>
            </div>
            <div class="actions">
                <form method="post" class="societe-select-wrap-019c" action="{{ route('societe.changer') }}">
                    <span class="select-logo-019c" aria-hidden="true"><img src="{{ asset($theme019b['logo']) }}" alt="" width="28" height="28"></span>
                    @csrf
                    <label class="sr-only" for="societe_id">Société active</label>
                    <select id="societe_id" name="societe_id" onchange="this.form.submit()">
                        @foreach(\Illuminate\Support\Facades\DB::table('societes')->where('actif', 1)->where(function ($q) {
                            if (auth()->user()->acces_groupe === 'aucun') {
                                $q->whereIn('id', \Illuminate\Support\Facades\DB::table('user_societes')->where('user_id', auth()->id())->select('societe_id'));
                            }
                        })->get() as $societe)
                            <option value="{{ $societe->id }}" @selected(session('societe_active_id') == $societe->id)>{{ $societe->nom }}</option>
                        @endforeach
                    </select>
                </form>
                <form method="post" action="{{ route('deconnexion') }}">
                    @csrf
                    <button type="submit" class="logout-019b">
                        @include('layouts.icon019b', ['name' => 'logout'])<span>Déconnexion</span>
                    </button>
                </form>
            </div>
        </header>
        <main>
            @if(session('succes'))
                <p role="status" class="flash-success">{{ session('succes') }}</p>
            @endif
            @yield('content')
        </main>
    </div>
</div>
<nav class="mobile-nav" aria-label="Navigation mobile">
    <a href="{{ route('tableau-de-bord') }}">@include('layouts.icon019b', ['name' => 'dashboard'])<span>Accueil</span></a>
    @if(\App\Support\AccesHolding::voir(auth()->user()))
        <a href="{{ route('holding.index') }}">@include('layouts.icon019b', ['name' => 'group'])<span>Holding</span></a>
    @endif
    <a href="{{ route('clients.index') }}">@include('layouts.icon019b', ['name' => 'clients'])<span>Clients</span></a>
    @can('viewAny', \App\Models\Facture::class)
        <a href="{{ route('factures.index') }}">@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures</span></a>
    @endcan
    @can('viewAny', \App\Models\RecouvrementDossier::class)
        <a href="{{ route('recouvrement.index') }}">@include('layouts.icon019b', ['name' => 'wallet'])<span>Relances</span></a>
    @endcan
</nav>
<details class="mobile-all-019">
    <summary>Menu complet</summary>
    <nav aria-label="Toutes les rubriques">
        @include('layouts.navigation019')
    </nav>
</details>
<script>if ('serviceWorker' in navigator) { navigator.serviceWorker.register('/sw.js').catch(() => {}); }</script>
</body>
</html>
```

### FILE: resources/views/dashboard.blade.php | MODE: replace
```php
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
```

### FILE: resources/views/holding/index.blade.php | MODE: replace
```php
@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div>
        <h1>Vue Holding</h1>
        <p class="muted">Consolidation en temps réel des sociétés enregistrées dans Fortitude Partners.</p>
    </div>
</div>
<form method="get" action="{{ route('holding.index') }}" class="finance-filters">
    <div class="field">
        <label for="annee">Année d'analyse</label>
        <input id="annee" name="annee" type="number" min="2001" max="2100" value="{{ $annee }}" required>
        @error('annee') <span role="alert" class="field-error">{{ $message }}</span> @enderror
    </div>
    <button type="submit">Actualiser</button>
    <span class="muted">Comparaison avec {{ $annee - 1 }} — situation des créances et dettes au {{ $rapport['date_situation'] }}.</span>
</form>

<p class="holding-coverage" role="status">{{ $rapport['nombre_societes'] }} société(s) enregistrée(s), dont {{ $rapport['nombre_actives'] }} active(s). Les sociétés non enregistrées ne sont pas incluses dans les totaux. Les sociétés inactives enregistrées restent comptabilisées.</p>

@php($n = $rapport['total']['annuel'][$annee])
@php($n1 = $rapport['total']['annuel'][$annee - 1])
@php($s = $rapport['total']['situation'])
<div class="finance-totals holding-totals">
    <article class="total-primary">
        <span>Facturé TTC {{ $annee }} — hors reprises Sage</span>
        <strong>{{ \App\Support\Montant::afficher($n['facture_ttc']) }}</strong>
        <small>{{ $n['nombre_factures'] }} facture(s) · {{ $annee - 1 }} : {{ \App\Support\Montant::afficher($n1['facture_ttc']) }}</small>
    </article>
    <article>
        <span>Facturé net {{ $annee }}</span>
        <strong>{{ \App\Support\Montant::afficher($n['facture_net']) }}</strong>
        <small>Avoirs imputés : {{ \App\Support\Montant::afficher($n['avoirs_imputes']) }}</small>
    </article>
    <article>
        <span>Encaissé {{ $annee }} — hors rejets</span>
        <strong>{{ \App\Support\Montant::afficher($n['encaisse']) }}</strong>
        <small>{{ $annee - 1 }} : {{ \App\Support\Montant::afficher($n1['encaisse']) }}</small>
    </article>
    <article>
        <span>Total dû clients — situation actuelle</span>
        <strong>{{ \App\Support\Montant::afficher($s['total_du']) }}</strong>
        <small>Échu {{ \App\Support\Montant::afficher($s['impaye_echu']) }} · non échu {{ \App\Support\Montant::afficher($s['non_echu']) }}</small>
    </article>
</div>



@php
    $mensuelHolding020j = array_map(static fn ($m) => [
        'label' => sprintf('%02d', $m['mois']),
        'values' => [$m['facture_n'], $m['facture_n1']],
    ], $rapport['mensuel']);
    $societesHolding020j = array_map(static fn ($societe) => [
        'label' => (string) $societe['nom'],
        'values' => [$societe['annuel'][$annee]['facture_ttc']],
    ], $rapport['societes']);
    $retardsHolding020j = [
        ['label' => '0–30 j', 'values' => [$s['tranche_0_30']]],
        ['label' => '31–60 j', 'values' => [$s['tranche_31_60']]],
        ['label' => '+60 j', 'values' => [$s['tranche_plus_60']]],
    ];
@endphp
<section class="ft-chart-card-020j ft-chart-primary-020j" aria-labelledby="titre-holding-020j">
    <div class="ft-chart-head-020j">
        <div><h2 id="titre-holding-020j">Évolution du facturé groupe</h2><p>12 mois · Facturé TTC hors reprises Sage · {{ $annee }} vs {{ $annee - 1 }}</p></div>
        <span class="ft-chart-unit-020j">MGA</span>
    </div>
    <div class="ft-chart-020j" data-ft-chart-type="line" data-ft-chart-title="Évolution du facturé TTC du groupe"
         data-ft-chart-labels="{{ json_encode([(string) $annee, (string) ($annee - 1)], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
         data-ft-chart-series="{{ json_encode($mensuelHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
        <p>Graphique indisponible sans JavaScript : voir la rubrique « Évolution mensuelle comparée » ci-dessous.</p>
    </div>
</section>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Contribution des sociétés au facturé TTC</span><small>Comparaison {{ $annee }}</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Sociétés enregistrées uniquement, y compris sociétés inactives. Les montants exacts figurent dans « Synthèse par société ».</p>
        <div class="ft-chart-020j" data-ft-chart-type="bar" data-ft-chart-title="Facturé TTC par société"
             data-ft-chart-labels="{{ json_encode(['Facturé TTC'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($societesHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Ouvrir « Synthèse par société » pour consulter les montants détaillés.</p>
        </div>
    </div>
</details>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Ancienneté des créances échues</span><small>Situation actuelle</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Balance âgée à la date de consultation, et non historique de l'année filtrée.</p>
        <div class="ft-chart-020j" data-ft-chart-type="bar" data-ft-chart-title="Créances échues par ancienneté"
             data-ft-chart-labels="{{ json_encode(['Créances échues'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($retardsHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Ouvrir « Créances, trésorerie et fournisseurs » pour les montants exacts.</p>
        </div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Synthèse par société — comparaison des résultats</span><small>Détail des sociétés</small></summary>
    <div class="ft-accordion-body-020h">
<div class="table-scroll holding-table">
    <table>
        <thead><tr><th>Société</th><th>Statut</th><th class="money">Facturé TTC {{ $annee }}</th><th class="money">Facturé net</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Échu actuel</th><th class="money">Total dû actuel</th><th class="money">Dette fournisseurs</th></tr></thead>
        <tbody>
        @forelse($rapport['societes'] as $societe)
            <tr>
                <td><strong>{{ $societe['nom'] }}</strong><br><small class="muted">{{ $societe['code'] }}</small></td>
                <td><span class="status {{ $societe['actif'] ? 'status-soldee' : 'status-rejete' }}">{{ $societe['actif'] ? 'Active' : 'Inactive' }}</span></td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['facture_ttc']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['facture_net']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['encaisse']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['impaye_echu']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['total_du']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['fournisseurs_restant']) }}</td>
            </tr>
        @empty
            <tr><td colspan="8">Aucune société enregistrée. La consolidation ne contient pas de données.</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr><th colspan="2">Total groupe</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['facture_ttc']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['facture_net']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['encaisse']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['impaye_echu']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['total_du']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_restant']) }}</th>
            </tr>
        </tfoot>
    </table>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Créances, trésorerie et fournisseurs</span><small>Situation actuelle</small></summary>
    <div class="ft-accordion-body-020h">
<div class="holding-sections">
    <section>
        <h2>Balance âgée — situation actuelle</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>0 à 30 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_0_30']) }}</dd>
                <dt>31 à 60 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_31_60']) }}</dd>
                <dt>Plus de 60 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_plus_60']) }}</dd>
                <dt>Non échu</dt><dd class="money">{{ \App\Support\Montant::afficher($s['non_echu']) }}</dd>
                <dt>Crédits clients</dt><dd class="money">{{ \App\Support\Montant::afficher($s['credit']) }}</dd>
                <dt>Écart total dû</dt><dd class="money">{{ \App\Support\Montant::afficher($rapport['total']['controle_du']) }}</dd>
            </dl>
        </div>
    </section>
    <section>
        <h2>Trésorerie et fournisseurs</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Reçu non déposé</dt><dd class="money">{{ \App\Support\Montant::afficher($s['non_depose']) }}</dd>
                <dt>Encaissé cette semaine</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_semaine']) }}</dd>
                <dt>Semaine précédente</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_semaine_precedente']) }}</dd>
                <dt>30 derniers jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_30_jours']) }}</dd>
                <dt>Dettes fournisseurs</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_restant']) }}</dd>
                <dt>Dont en retard</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_retard']) }}</dd>
                <dt>Échéances proches</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_proche']) }}</dd>
            </dl>
        </div>
    </section>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Commercial, opérations, stocks et résiliations</span><small>Indicateurs complémentaires</small></summary>
    <div class="ft-accordion-body-020h">
<div class="holding-sections">
    <section>
        <h2>Suivi des opérations</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Clients</dt><dd>{{ $rapport['total']['compteurs']['clients'] }}</dd>
                <dt>Réclamations ouvertes</dt><dd>{{ $rapport['total']['compteurs']['reclamations_ouvertes'] }}</dd>
                <dt>Relances à effectuer</dt><dd>{{ $rapport['total']['compteurs']['relances_a_faire'] }}</dd>
                <dt>Promesses dépassées</dt><dd>{{ $rapport['total']['compteurs']['promesses_depassees'] }}</dd>
                <dt>Proformas validées {{ $annee }}</dt><dd>{{ $n['proformas_validees'] }}</dd>
                <dt>CA signé HT {{ $annee }}</dt><dd class="money">{{ \App\Support\Montant::afficher($n['ca_signe_ht']) }}</dd>
                <dt>Taux de recouvrement</dt><dd>{{ $n['taux_recouvrement'] === null ? 'Non calculable' : $n['taux_recouvrement'].' %' }}</dd>
            </dl>
        </div>
    </section>
    <section>
        <h2>Stock et résiliations</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Stock valorisé (achat)</dt><dd class="money">{{ \App\Support\Montant::afficher($s['stock_valeur']) }}</dd>
                <dt>Articles sous seuil</dt><dd>{{ $rapport['total']['compteurs']['articles_sous_seuil'] }}</dd>
                <dt>Articles en rupture</dt><dd>{{ $rapport['total']['compteurs']['articles_rupture'] }}</dd>
                <dt>Articles sans prix d'achat</dt><dd>{{ $rapport['total']['compteurs']['articles_non_valorises'] }}</dd>
                <dt>Résiliations {{ $annee }}</dt><dd>{{ $rapport['total']['compteurs']['resiliations'] }}</dd>
                @foreach($rapport['total']['resiliations_trimestres'] as $trimestre => $nombre)
                    <dt>T{{ $trimestre }}</dt><dd>{{ $nombre }} résiliation(s)</dd>
                @endforeach
            </dl>
        </div>
    </section>
</div>
    </div>
</details>


<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Évolution mensuelle comparée — groupe</span><small>N / N-1</small></summary>
    <div class="ft-accordion-body-020h">
<p class="muted">Facturé TTC hors reprises et encaissé hors rejets, par date d'écriture. Années {{ $annee }} et {{ $annee - 1 }}.</p>
<div class="table-scroll holding-table">
    <table>
        <thead><tr><th>Mois</th><th class="money">Facturé {{ $annee }}</th><th class="money">Facturé {{ $annee - 1 }}</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Encaissé {{ $annee - 1 }}</th></tr></thead>
        <tbody>
        @foreach($rapport['mensuel'] as $mois)
            <tr><td>{{ sprintf('%02d', $mois['mois']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['facture_n']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['facture_n1']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['encaisse_n']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['encaisse_n1']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Méthodologie et limites des données</span><small>À consulter</small></summary>
    <div class="ft-accordion-body-020h">
<p class="muted holding-note">Données au {{ $rapport['date_situation'] }} : la balance âgée, les dettes fournisseurs, les stocks et le suivi sont des situations actuelles, non des photographies historiques de l'année filtrée. Les paiements fournisseurs sont cumulés par facture dans le schéma actuel ; leur évolution mensuelle n'est donc pas calculable de manière fiable. Les vues de recouvrement et de stock nécessitent encore validation métier. Le CA signé est exprimé hors taxe. Aucun montant fictif n'est ajouté pour les sociétés absentes.</p>
    </div>
</details>
@endsection
```

### FILE: app/Support/Graphiques020J.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Séries de présentation du tableau de bord de la société active.
 * Les données financières ne sont jamais calculées pour un profil non habilité.
 * L'agrégation est faite par MySQL ; seuls 12 points par année arrivent au navigateur.
 * Les chaînes DECIMAL sont conservées jusqu'au rendu graphique (approximation visuelle).
 */
final class Graphiques020J
{
    /** @return list<array{mois:int,facture_n:string,facture_n1:string,encaisse_n:string,encaisse_n1:string}> */
    public static function mensuelSociete(User $user, int $annee): array
    {
        if (! AccesComptable::voir($user)) {
            return [];
        }
        if ($annee < 2001 || $annee > 2100) {
            return [];
        }
        $id = SocieteActive::id($user);
        $debut = sprintf('%04d-01-01', $annee - 1);
        $fin = sprintf('%04d-12-31', $annee);

        $serie = [];
        foreach (range(1, 12) as $mois) {
            $serie[$mois] = [
                'mois' => $mois, 'facture_n' => '0.00', 'facture_n1' => '0.00',
                'encaisse_n' => '0.00', 'encaisse_n1' => '0.00',
            ];
        }
        $factures = DB::table('factures')->where('societe_id', $id)
            ->where('origine', 'facture')->whereBetween('date_facture', [$debut, $fin])
            ->selectRaw('YEAR(date_facture) AS annee, MONTH(date_facture) AS mois')
            ->selectRaw('COALESCE(SUM(montant_ht + tva),0) AS total')
            ->groupByRaw('YEAR(date_facture), MONTH(date_facture)')->get();
        foreach ($factures as $ligne) {
            $mois = (int) $ligne->mois;
            if (! isset($serie[$mois])) { continue; }
            $cle = (int) $ligne->annee === $annee ? 'facture_n' : 'facture_n1';
            $serie[$mois][$cle] = (string) $ligne->total;
        }
        $encaissements = DB::table('encaissements')->where('societe_id', $id)
            ->where('statut', '<>', 'rejete')->whereBetween('date_encaissement', [$debut, $fin])
            ->selectRaw('YEAR(date_encaissement) AS annee, MONTH(date_encaissement) AS mois')
            ->selectRaw('COALESCE(SUM(montant),0) AS total')
            ->groupByRaw('YEAR(date_encaissement), MONTH(date_encaissement)')->get();
        foreach ($encaissements as $ligne) {
            $mois = (int) $ligne->mois;
            if (! isset($serie[$mois])) { continue; }
            $cle = (int) $ligne->annee === $annee ? 'encaisse_n' : 'encaisse_n1';
            $serie[$mois][$cle] = (string) $ligne->total;
        }
        return array_values($serie);
    }
}
```

### FILE: public/css/fortitude020j.css | MODE: create
```css
/* 020-J : graphiques décisionnels sans décoration intrusive ni ruban. */
.fortitude-019d .ft-chart-card-020j,
.fortitude-019d .ft-chart-fold-020j {
  background: var(--work-surface,#fffefa);
  border: 1px solid var(--work-border,#ded8d0);
  border-radius: 8px;
  box-shadow: none;
  margin: 14px 0;
  min-width: 0;
}
.fortitude-019d .ft-chart-card-020j { padding: 20px 22px 15px; }
.fortitude-019d .ft-chart-head-020j { display:flex;justify-content:space-between;gap:14px;align-items:flex-start;margin-bottom:13px; }
.fortitude-019d .ft-chart-head-020j h2 { font-size:17px;line-height:1.35;color:var(--work-ink,#243140);margin:0 0 4px;font-weight:700; }
.fortitude-019d .ft-chart-head-020j p,.fortitude-019d .ft-chart-intro-020j { font-size:12px;color:#526274;margin:0;line-height:1.6; }
.fortitude-019d .ft-chart-intro-020j { margin-bottom:12px; }
.fortitude-019d .ft-chart-unit-020j {font-size:11px;font-weight:700;color:#526274;background:#f1eee9;padding:5px 8px;border-radius:4px;}
.fortitude-019d .ft-chart-020j { width:100%; max-width:100%; overflow:hidden; min-height:100px; color:#526274;font-size:12px; }
.fortitude-019d .ft-chart-020j svg { display:block;width:100%;height:auto;max-height:350px;overflow:visible; }
.fortitude-019d .ft-chart-020j .ft-grid-020j {stroke:#e6e3df;stroke-width:1;}
.fortitude-019d .ft-chart-020j .ft-axis-020j {fill:#536172;font-size:11px;}
.fortitude-019d .ft-chart-020j .ft-line-primary-020j {stroke:var(--brand-accent,#3a5779);}
.fortitude-019d .ft-chart-020j .ft-line-secondary-020j {stroke:#8b94a1;stroke-dasharray:6 4;}
.fortitude-019d .ft-chart-020j .ft-dot-primary-020j,.fortitude-019d .ft-chart-020j .ft-bar-020j {fill:var(--brand-accent,#3a5779);}
.fortitude-019d .ft-chart-020j .ft-dot-secondary-020j {fill:#8b94a1;}
.fortitude-019d .ft-chart-legend-020j {display:flex;align-items:center;flex-wrap:wrap;gap:8px 20px;margin-top:5px;font-size:12px;color:#415063;}
.fortitude-019d .ft-chart-legend-020j span {display:inline-flex;align-items:center;gap:7px;}
.fortitude-019d .ft-chart-legend-020j i {width:18px;height:3px;background:var(--brand-accent,#3a5779);display:block;border-radius:2px;}
.fortitude-019d .ft-chart-legend-020j span:nth-child(2) i {background:#8b94a1;}
.fortitude-019d .ft-chart-table-toggle-020j {margin-top:10px;border-top:1px solid var(--work-border,#ded8d0);padding-top:10px;}
.fortitude-019d .ft-chart-table-toggle-020j > summary {cursor:pointer;font-size:12px;font-weight:600;color:#425469;padding:5px 0;}
.fortitude-019d .ft-chart-table-toggle-020j .table-scroll {margin-top:10px;box-shadow:none;}
.fortitude-019d .ft-chart-fold-020j > .ft-accordion-summary-020h {font-size:14px;}
.fortitude-019d .ft-chart-empty-020j {padding:35px 10px;text-align:center;color:#526274;}
@media(max-width:640px){
 .fortitude-019d .ft-chart-card-020j {padding:14px 12px;}
 .fortitude-019d .ft-chart-head-020j h2 {font-size:15px;}
 .fortitude-019d .ft-chart-unit-020j {font-size:10px;}
 .fortitude-019d .ft-chart-020j .ft-axis-020j {font-size:12px;}
}
```

### FILE: public/js/fortitude020j.js | MODE: create
```javascript
/* 020-J — SVG local, aucun CDN, aucun calcul financier côté navigateur. */
(() => {
  'use strict';
  const NS = 'http://www.w3.org/2000/svg';
  const make = (tag, attrs = {}, content = null) => {
    const node = document.createElementNS(NS, tag);
    Object.entries(attrs).forEach(([key, value]) => node.setAttribute(key, String(value)));
    if (content !== null) node.textContent = String(content);
    return node;
  };
  const euro = (n) => {
    if (!Number.isFinite(n)) return '—';
    const a = Math.abs(n);
    const scale = a >= 1e9 ? 1e9 : a >= 1e6 ? 1e6 : a >= 1e3 ? 1e3 : 1;
    const suffix = scale === 1e9 ? ' Md' : scale === 1e6 ? ' M' : scale === 1e3 ? ' k' : '';
    return new Intl.NumberFormat('fr-FR', {maximumFractionDigits:scale === 1 ? 0 : 1}).format(n/scale) + suffix;
  };
  const fmt = n => new Intl.NumberFormat('fr-FR', {maximumFractionDigits:2}).format(n) + ' Ar';
  const isValid = v => /^-?\d+(?:\.\d+)?$/.test(String(v)) && Number.isFinite(Number(v)) && Number(v)>=0;
  function parse(el) {
    const labels = JSON.parse(el.dataset.ftChartLabels || '[]');
    const items = JSON.parse(el.dataset.ftChartSeries || '[]');
    if (!Array.isArray(labels) || !Array.isArray(items) || items.length > 72 ||
        !items.every(r => typeof r.label==='string' && r.label.length<=180 &&
           Array.isArray(r.values) && r.values.length===labels.length && r.values.every(isValid))) return null;
    return {labels:labels.map(String).slice(0,3), items};
  }
  function renderLine(svg, data) {
    const W=760,H=268, L=67,R=19,T=20,B=35;
    const aw=W-L-R, ah=H-T-B;
    svg.setAttribute('viewBox',`0 0 ${W} ${H}`);
    const values=data.items.flatMap(r=>r.values.map(Number));
    const max=Math.max(0,...values);
    const top=max===0?1:max*1.12;
    const x=i=>L+(data.items.length<2?aw/2:i*aw/(data.items.length-1));
    const y=v=>T+ah-(v/top)*ah;
    for(let i=0;i<=4;i++){
      const yy=T+ah*i/4;
      svg.append(make('line',{x1:L,x2:W-R,y1:yy,y2:yy,class:'ft-grid-020j'}));
      svg.append(make('text',{x:L-10,y:yy+4,'text-anchor':'end',class:'ft-axis-020j'},euro(top*(4-i)/4)));
    }
    data.items.forEach((r,i)=>{
      if(i%Math.max(1,Math.ceil(data.items.length/12))!==0)return;
      svg.append(make('text',{x:x(i),y:H-9,'text-anchor':'middle',class:'ft-axis-020j'},r.label));
    });
    data.labels.slice(0,2).forEach((label, k)=>{
      const cls=k===0?'primary':'secondary';
      const points=data.items.map((r,i)=>`${x(i).toFixed(2)},${y(Number(r.values[k])).toFixed(2)}`).join(' ');
      svg.append(make('polyline',{points,fill:'none','stroke-width':3,'stroke-linecap':'round','stroke-linejoin':'round',class:`ft-line-${cls}-020j`}));
      data.items.forEach((r,i)=>{
        const dot=make('circle',{cx:x(i),cy:y(Number(r.values[k])),r:4,class:`ft-dot-${cls}-020j`});
        dot.append(make('title',{},`${r.label} — ${label} : ${fmt(Number(r.values[k]))}`));
        svg.append(dot);
      });
    });
  }
  function renderBar(svg, data) {
    const n=data.items.length, W=760, rowH=37, H=Math.max(105,n*rowH+30), L=180, R=82;
    const aw=W-L-R;
    svg.setAttribute('viewBox',`0 0 ${W} ${H}`);
    const max=Math.max(0,...data.items.map(r=>Number(r.values[0])));
    const top=max===0?1:max*1.07;
    [0,.5,1].forEach(p=>{
      const xx=L+p*aw;
      svg.append(make('line',{x1:xx,x2:xx,y1:8,y2:H-12,class:'ft-grid-020j'}));
    });
    data.items.forEach((r,i)=>{
      const yy=13+i*rowH;
      const value=Number(r.values[0]);
      const safeLabel=r.label.length>26?r.label.slice(0,25)+'…':r.label;
      svg.append(make('text',{x:L-12,y:yy+16,'text-anchor':'end',class:'ft-axis-020j'},safeLabel));
      const bar=make('rect',{x:L,y:yy,width:Math.max(0,value/top*aw),height:21,rx:3,class:'ft-bar-020j'});
      bar.append(make('title',{},`${r.label} : ${fmt(value)}`));
      svg.append(bar);
      svg.append(make('text',{x:L+Math.max(0,value/top*aw)+7,y:yy+16,class:'ft-axis-020j'},euro(value)));
    });
    if(n===0){svg.append(make('text',{x:W/2,y:65,'text-anchor':'middle',class:'ft-axis-020j'},'Aucune société enregistrée'));}
  }
  function draw(el){
    if(el.dataset.ftRendered==='1' || el.closest('details:not([open])'))return;
    let data;
    try {data=parse(el);}catch(_){data=null;}
    if(!data || !['line','bar'].includes(el.dataset.ftChartType))return;
    const svg=make('svg',{role:'img','aria-label':el.dataset.ftChartTitle||'Graphique',preserveAspectRatio:'xMinYMin meet'});
    const title=make('title',{},el.dataset.ftChartTitle||'Graphique');
    svg.append(title);
    try {
      if(el.dataset.ftChartType==='line')renderLine(svg,data);
      else renderBar(svg,data);
    }catch(_){return;}
    const legend=document.createElement('div'); legend.className='ft-chart-legend-020j';
    if(el.dataset.ftChartType==='line'){
      data.labels.slice(0,2).forEach(label=>{
        const span=document.createElement('span'), mark=document.createElement('i');
        span.append(mark,document.createTextNode(label));legend.append(span);
      });
    }
    el.replaceChildren(svg,legend);
    el.dataset.ftRendered='1';
  }
  function init(){
    const nodes=[...document.querySelectorAll('.ft-chart-020j[data-ft-chart-series]')];
    nodes.forEach(el=>{
      const owner=el.closest('details');
      if(owner){owner.addEventListener('toggle',()=>{if(owner.open)draw(el);});}
      else draw(el);
    });
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});
  else init();
})();
```

### FILE: tests/Unit/GraphiquesDecisionnels020JTest.php | MODE: create
```php
<?php
declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

final class GraphiquesDecisionnels020JTest extends TestCase
{
    private static function contenu(string $path): string
    {
        $file = dirname(__DIR__, 2).'/'.$path;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function test_layout_charge_les_assets_locaux_sans_cdn(): void
    {
        $layout=self::contenu('resources/views/layouts/app.blade.php');
        self::assertStringContainsString('/css/fortitude020j.css', $layout);
        self::assertStringContainsString('/js/fortitude020j.js', $layout);
        self::assertStringNotContainsString('cdn.jsdelivr', $layout);
    }

    public function test_tableau_de_bord_protege_les_graphiques_financiers(): void
    {
        $vue=self::contenu('resources/views/dashboard.blade.php');
        $pos=strpos($vue, 'Graphiques020J::mensuelSociete');
        self::assertNotFalse($pos);
        $avant=substr($vue, max(0,$pos-500),500);
        self::assertStringContainsString('@if($indicateurs !== null)', $avant);
        self::assertStringContainsString('ft-chart-table-toggle-020j', $vue);
        self::assertStringContainsString('Montant::afficher', $vue);
    }

    public function test_requetes_filtrees_par_societe_et_droits(): void
    {
        $source=self::contenu('app/Support/Graphiques020J.php');
        self::assertStringContainsString('AccesComptable::voir($user)', $source);
        self::assertStringContainsString('SocieteActive::id($user)', $source);
        self::assertSame(2, substr_count($source,"->where('societe_id', $id)"));
        self::assertStringContainsString("->where('origine', 'facture')",$source);
        self::assertStringContainsString("->where('statut', '<>', 'rejete')",$source);
        self::assertSame(2,substr_count($source,"->groupByRaw('YEAR("));
    }

    public function test_vue_holding_reutilise_les_resultats_du_service(): void
    {
        $vue=self::contenu('resources/views/holding/index.blade.php');
        self::assertStringContainsString("$"."rapport['mensuel']",$vue);
        self::assertStringContainsString("$"."rapport['societes']",$vue);
        self::assertStringContainsString('retardsHolding020j',$vue);
        self::assertSame(3,substr_count($vue,'data-ft-chart-title='));
        self::assertSame(5,substr_count($vue,'holding-accordion-020i')); // Les cinq panneaux 020-I sont conservés.
        self::assertStringContainsString('Évolution mensuelle comparée', $vue);
    }

    public function test_graphiques_secondaires_replies_par_defaut(): void
    {
        $vue=self::contenu('resources/views/holding/index.blade.php');
        self::assertSame(2,substr_count($vue,'<details class="ft-accordion-020h ft-chart-fold-020j">'));
        self::assertStringNotContainsString('<details open', $vue);
        self::assertSame(2,substr_count($vue,'<table>'));
    }

    public function test_svg_sans_dependance_externe_et_chargement_progressif(): void
    {
        $js=self::contenu('public/js/fortitude020j.js');
        self::assertStringContainsString("closest('details:not([open])')",$js);
        self::assertStringContainsString("addEventListener('toggle'",$js);
        self::assertStringContainsString("createElementNS",$js);
        self::assertStringNotContainsString('fetch(', $js);
        self::assertStringNotContainsString('innerHTML', $js);
    }

    public function test_les_styles_ne_retouchent_pas_la_navigation(): void
    {
        $css=self::contenu('public/css/fortitude020j.css');
        self::assertStringContainsString('.ft-chart-card-020j', $css);
        self::assertStringNotContainsString('.sidebar', $css);
        self::assertStringNotContainsString('.top {', $css);
    }
}
```

### FILE: phpunit.fortitude020j.xml | MODE: create
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd" bootstrap="vendor/autoload.php" colors="true">
  <testsuites><testsuite name="Fortitude 020-J — Graphiques décisionnels"><file>tests/Unit/GraphiquesDecisionnels020JTest.php</file></testsuite></testsuites>
</phpunit>
```

