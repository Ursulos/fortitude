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
                @include('notifications039.cloche')
                <a class="button-link" href="{{ route('compte032.mot-de-passe') }}">Mon mot de passe</a>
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
