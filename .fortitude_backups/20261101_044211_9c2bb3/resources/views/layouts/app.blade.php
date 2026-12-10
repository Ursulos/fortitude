<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#263440">
    <link rel="manifest" href="/manifest.webmanifest">
    <title>Fortitude Partners</title>
    <link rel="stylesheet" href="/css/fortitude.css">
</head>
<body>
<div class="shell">
    <aside class="sidebar">
        <strong>FORTITUDE <small>PARTNERS</small></strong>
        <nav aria-label="Navigation principale">
            <a href="{{ route('tableau-de-bord') }}">Tableau de bord</a>
            @if(\App\Support\AccesHolding::voir(auth()->user()))
                <a href="{{ route('holding.index') }}">Vue Holding</a>
                <a href="{{ route('groupe017.index') }}">Gouvernance groupe</a>
            @endif
            <span class="nav-section">Référentiel</span>
            <a href="{{ route('clients.index') }}">Clients</a>
            @can('import', \App\Models\Client::class)
                <a href="{{ route('clients.import') }}">Importer des clients</a>
            @endcan
            @can('viewAny', \App\Models\Facture::class)
                <span class="nav-section">Gestion financière</span>
                <a href="{{ route('factures.index') }}">Factures</a>
                <a href="{{ route('encaissements.index') }}">Encaissements</a>
                <a href="{{ route('encaissements.a-creer') }}">Factures à créer</a>
                <a href="{{ route('avoirs.index') }}">Avoirs</a>
                <a href="{{ route('rapprochement.index') }}">Rapprochement</a>
                <a href="{{ route('statistiques.periode') }}">Statistiques par période</a>
                @can('create', \App\Models\Facture::class)
                    <a href="{{ route('imports-financiers.index') }}">Importer les écritures</a>
                @endcan
            @endcan
            @can('viewAny', \App\Models\FactureFournisseur::class)
                <span class="nav-section">Fournisseurs</span>
                <a href="{{ route('fournisseurs.index') }}">Factures fournisseurs</a>
            @endcan
            @can('viewAny', \App\Models\Reclamation::class)
                <span class="nav-section">Réclamations</span>
                <a href="{{ route('reclamations.index') }}">Réclamations clients</a>
            @endcan
            @can('viewAny', \App\Models\TicketService::class)
                <span class="nav-section">Opérations</span>
                <a href="{{ route('operations.index') }}">Tickets · Interventions · Maintenance</a>
            @endcan
            @can('viewAny', \App\Models\PrevisionTresorerie::class)
                <span class="nav-section">Trésorerie</span>
                <a href="{{ route('tresorerie.index') }}">Prévisions · Flux</a>
            @endcan
            @can('viewAny', \App\Models\TacheOperationnelle::class)
                <span class="nav-section">Productivité</span>
                <a href="{{ route('travail018.index') }}">Mon travail · Tâches · Notifications</a>
            @endcan
            {{-- MENU-RECOUVREMENT --}}
            @can('viewAny', \App\Models\Prospect::class)
                <span class="nav-section">Commercial</span>
                <a href="{{ route('commercial.index') }}">Pipeline · Devis · Proformas</a>
                <a href="{{ route('contrats.index') }}">Contrats · Échéances</a>
            @endcan
            @can('viewAny', \App\Models\RecouvrementDossier::class)
                <span class="nav-section">Recouvrement</span>
                <a href="{{ route('recouvrement.index') }}">Situation clients</a>
                <a href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">Relances à faire</a>
                <a href="{{ route('recouvrement.rapport') }}">Compte rendu journalier</a>
            @endcan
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
<script>if ('serviceWorker' in navigator) { navigator.serviceWorker.register('/sw.js').catch(() => {}); }</script>
</body>
</html>
