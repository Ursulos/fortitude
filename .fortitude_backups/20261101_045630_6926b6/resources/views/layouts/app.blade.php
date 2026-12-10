<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#263440">
    <link rel="manifest" href="/manifest.webmanifest">
    <title>Fortitude Partners</title>
    <link rel="stylesheet" href="/css/fortitude.css">
    <link rel="stylesheet" href="/css/fortitude019.css">
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <strong>FORTITUDE <small>PARTNERS</small></strong>
        <nav aria-label="Navigation principale" class="nav-019">
            @include('layouts.navigation019')
        </nav>
    </aside>
    <div class="main">
        <header class="top">
            <span>Gestion financière</span>
            <div class="actions">
                <form method="post" action="{{ route('societe.changer') }}">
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
                    <button type="submit">Déconnexion</button>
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
    <a href="{{ route('tableau-de-bord') }}">Accueil</a>
    @if(\App\Support\AccesHolding::voir(auth()->user()))
        <a href="{{ route('holding.index') }}">Holding</a>
    @endif
    <a href="{{ route('clients.index') }}">Clients</a>
    @can('viewAny', \App\Models\Facture::class)
        <a href="{{ route('factures.index') }}">Factures</a>
    @endcan
    @can('viewAny', \App\Models\RecouvrementDossier::class)
        <a href="{{ route('recouvrement.index') }}">Relances</a>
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
