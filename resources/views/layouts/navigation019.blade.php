<a class="nav-home-019" href="{{ route('tableau-de-bord') }}" @if(request()->routeIs('tableau-de-bord')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau de bord</span></a>
@if(\App\Support\AccesDirection021L::societe(auth()->user()))
<a class="nav-home-019" href="{{ route('direction021l.index') }}" @if(request()->routeIs('direction021l.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage de direction</span></a>
@endif
@if(\App\Support\AccesHolding::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('holding.*', 'groupe017.*', 'groupe032.*', 'direction021l.groupe', 'refact023.*', 'mandats024.*', 'pipeline025.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'group'])<span>Holding et gouvernance</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('direction021l.groupe') }}" @if(request()->routeIs('direction021l.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif de direction</span></a>
            <a href="{{ route('holding.index') }}" @if(request()->routeIs('holding.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Vue Holding</span></a>
            <a href="{{ route('groupe017.index') }}" @if(request()->routeIs('groupe017.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Gouvernance groupe</span></a>
            @if((string)(auth()->user()->acces_groupe ?? '') === 'complet')
                <a href="{{ route('groupe032.utilisateurs') }}" @if(request()->routeIs('groupe032.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Utilisateurs</span></a>
            @endif
            @if(\App\Support\AccesRefacturation023::consulter(auth()->user()))
                <a href="{{ route('refact023.index') }}" @if(request()->routeIs('refact023.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Refacturation interne</span></a>
            @endif
            @if(\App\Support\AccesMandats024::consulter(auth()->user()))
                <a href="{{ route('mandats024.index') }}" @if(request()->routeIs('mandats024.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'group'])<span>Mandats de service</span></a>
            @endif
            @if(\App\Support\AccesDevis025::consulterGroupe(auth()->user()))
                <a href="{{ route('pipeline025.index') }}" @if(request()->routeIs('pipeline025.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pipeline commercial groupe</span></a>
            @endif
            @if((string)(auth()->user()->acces_groupe ?? '') === 'complet')
                <a href="{{ route('modules022.index') }}" @if(request()->routeIs('modules022.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Modules et habilitations</span></a>
            @endif
        </div>
    </details>
@endif
@can('viewAny', \App\Models\Client::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients'))
    <details class="nav-group-019" @if(request()->routeIs('clients.*', 'agences019.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients et agences</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients')) <a href="{{ route('clients.index') }}" @if(request()->routeIs('clients.index', 'clients.show', 'clients.360', 'clients.edit', 'clients.create')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Clients 360°</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients')) <a href="{{ route('agences019.index') }}" @if(request()->routeIs('agences019.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'agency'])<span>Agences</span></a> @endif
            @can('import', \App\Models\Client::class)@if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'clients')) <a href="{{ route('clients.import') }}">@include('layouts.icon019b', ['name' => 'import'])<span>Importer des clients</span></a> @endif@endcan
        </div>
    </details>
    @endif
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('import', \App\Models\Client::class)
    || \App\Support\AccesComptable::ecrire(auth()->user())
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Client::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'importations'))
    <details class="nav-group-019" @if(request()->routeIs('imports020.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'import'])<span>Importation des données</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'importations')) <a href="{{ route('imports020.index') }}" @if(request()->routeIs('imports020.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Centre d'importation</span></a> @endif
        </div>
    </details>
    @endif
@endif
@can('viewAny', \App\Models\Prospect::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'contrats'))
    <details class="nav-group-019" @if(request()->routeIs('commercial.*', 'contrats.*', 'performance021k.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Gestion commerciale</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href="{{ route('commercial.index') }}" @if(request()->routeIs('commercial.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Prospects · Devis · Proformas</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href="{{ route('performance021k.index') }}" @if(request()->routeIs('performance021k.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Performance des commerciaux</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href="{{ route('commercial.devis.index') }}" @if(request()->routeIs('commercial.devis.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Devis commerciaux</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'commercial')) <a href="{{ route('commercial.devis.relances') }}" @if(request()->routeIs('commercial.devis.relances')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Relances de devis</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'contrats')) <a href="{{ route('contrats.index') }}" @if(request()->routeIs('contrats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Contrats · Échéances</span></a> @endif
        </div>
    </details>
    @endif
@endcan
@if(\App\Support\AccesStock021I::voir(auth()->user()))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'stock') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'resiliations'))
    <details class="nav-group-019" @if(request()->routeIs('stock021i.*','resiliations021j.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stocks et équipements</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'stock')) <a href="{{ route('stock021i.index') }}" @if(request()->routeIs('stock021i.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Stock · Matériel chez les clients</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'resiliations')) <a href="{{ route('resiliations021j.index') }}" @if(request()->routeIs('resiliations021j.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'contract'])<span>Résiliations · Retours de matériel</span></a> @endif
        </div>
    </details>
    @endif
@endif
@if(\App\Support\AccesCatalogue021::voir(auth()->user()))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'catalogue'))
    <details class="nav-group-019" @if(request()->routeIs('catalogue021.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Catalogue commercial</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'catalogue')) <a href="{{ route('catalogue021.index') }}" @if(request()->routeIs('catalogue021.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'briefcase'])<span>Produits · Services · Tarifs</span></a> @endif
        </div>
    </details>
    @endif
@endif
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Facture::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\FactureFournisseur::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\PrevisionTresorerie::class))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'fournisseurs') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie') || \App\Support\ModulesSocietes022::autorise(auth()->user(), 'resultats'))
    <details class="nav-group-019" @if(request()->routeIs('factures.*','encaissements.*','avoirs.*','rapprochement.*','statistiques.*','imports-financiers.*','tresorerie.*','tresorerie021f.*','tresorerie021g.*','resultats021h.*','fournisseurs.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'finance'])<span>Finance et trésorerie</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\Facture::class)
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('factures.index') }}" @if(request()->routeIs('factures.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation') && \App\Support\AccesComptable::voir(auth()->user())) <a href="{{ route('factures.devis.index') }}" @if(request()->routeIs('factures.devis.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Devis à facturer</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('encaissements.index') }}" @if(request()->routeIs('encaissements.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Encaissements</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('encaissements.a-creer') }}" @if(request()->routeIs('encaissements.a-creer')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'invoice'])<span>Factures à créer</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('avoirs.index') }}" @if(request()->routeIs('avoirs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Avoirs</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('rapprochement.index') }}" @if(request()->routeIs('rapprochement.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'link'])<span>Rapprochement</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'facturation')) <a href="{{ route('statistiques.periode') }}" @if(request()->routeIs('statistiques.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Statistiques par période</span></a> @endif
            @can('create', \App\Models\Facture::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'importations')) <a href="{{ route('imports-financiers.index') }}" @if(request()->routeIs('imports-financiers.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'import'])<span>Importer les écritures</span></a> @endif
            @endcan
            @endcan
            @can('viewAny', \App\Models\FactureFournisseur::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'fournisseurs')) <a href="{{ route('fournisseurs.index') }}" @if(request()->routeIs('fournisseurs.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'truck'])<span>Factures fournisseurs</span></a> @endif
            @endcan
            @can('viewAny', \App\Models\PrevisionTresorerie::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('tresorerie.index') }}" @if(request()->routeIs('tresorerie.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Trésorerie</span></a> @endif
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('tresorerie021f.index') }}" @if(request()->routeIs('tresorerie021f.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Décaissements réalisés</span></a> @endif
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'tresorerie')) <a href="{{ route('tresorerie021g.index') }}" @if(request()->routeIs('tresorerie021g.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'finance'])<span>Soldes et rapprochements</span></a> @endif
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'resultats')) <a href="{{ route('resultats021h.index') }}" @if(request()->routeIs('resultats021h.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Résultat de gestion</span></a> @endif
                @if(in_array((string)(auth()->user()->acces_groupe ?? ''),['lecture','complet'],true))
                    <a href="{{ route('resultats021h.groupe') }}" @if(request()->routeIs('resultats021h.groupe')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Comparatif résultats groupe</span></a>
                @endif
            @endcan
        </div>
    </details>
    @endif
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement'))
    <details class="nav-group-019" @if(request()->routeIs('recouvrement.*','pilotage021c.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wallet'])<span>Recouvrement</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('recouvrement.index') }}" @if(request()->routeIs('recouvrement.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wallet'])<span>Situation clients</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('pilotage021c.index') }}" @if(request()->routeIs('pilotage021c.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Pilotage financier avancé</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">@include('layouts.icon019b', ['name' => 'wallet'])<span>Relances à faire</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'recouvrement')) <a href="{{ route('recouvrement.rapport') }}" @if(request()->routeIs('recouvrement.rapport')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Compte rendu journalier</span></a> @endif
        </div>
    </details>
    @endif
@endcan
@if(\Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\Reclamation::class)
    || \Illuminate\Support\Facades\Gate::allows('viewAny', \App\Models\TicketService::class))
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations'))
    <details class="nav-group-019" @if(request()->routeIs('operations.*','reclamations.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'wrench'])<span>Service et opérations</span></summary>
        <div class="nav-links-019">
            @can('viewAny', \App\Models\TicketService::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('operations.index') }}" @if(request()->routeIs('operations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>SAV · Interventions · Maintenance</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('operations.parc.index') }}" @if(request()->routeIs('operations.parc.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Parc d'équipements</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('operations.preventif.index') }}" @if(request()->routeIs('operations.preventif.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Maintenance préventive</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('operations.planning.index') }}" @if(request()->routeIs('operations.planning.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Planning techniciens</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('operations.tableau.index') }}" @if(request()->routeIs('operations.tableau.*', 'operations.sla.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'chart'])<span>Tableau de bord exploitation</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations') && \App\Support\AccesGardiennage030::voir(auth()->user())) <a href="{{ route('operations.garde.index') }}" @if(request()->routeIs('operations.garde.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'wrench'])<span>Gardiennage (Sentinel)</span></a> @endif
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations') && \App\Support\AccesAlarmes035::voir(auth()->user())) <a href="{{ route('operations.alarmes.index') }}" @if(request()->routeIs('operations.alarmes.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'shield'])<span>Télésurveillance (Aegis)</span></a> @endif
            @endcan
            @can('viewAny', \App\Models\Reclamation::class)
                @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'operations')) <a href="{{ route('reclamations.index') }}" @if(request()->routeIs('reclamations.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'alert'])<span>Réclamations clients</span></a> @endif
            @endcan
        </div>
    </details>
    @endif
@endif
@if(\App\Support\AccesRh034::voir(auth()->user()))
    <details class="nav-group-019" @if(request()->routeIs('rh.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'clients'])<span>Ressources humaines</span></summary>
        <div class="nav-links-019">
            <a href="{{ route('rh.index') }}" @if(request()->routeIs('rh.index')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'dashboard'])<span>Tableau RH</span></a>
            <a href="{{ route('rh.salaries') }}" @if(request()->routeIs('rh.salaries*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'clients'])<span>Dossiers du personnel</span></a>
            <a href="{{ route('rh.conges') }}" @if(request()->routeIs('rh.conges*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Congés</span></a>
        </div>
    </details>
@endif
@if(\App\Support\AccesAchats038::voir(auth()->user()))
    <a href="{{ route('achats.index') }}" @if(request()->routeIs('achats.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'receipt'])<span>Demandes d’achat</span></a>
@endif
@can('viewAny', \App\Models\TacheOperationnelle::class)
    @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'travail'))
    <details class="nav-group-019" @if(request()->routeIs('travail018.*')) open @endif>
        <summary>@include('layouts.icon019b', ['name' => 'tasks'])<span>Mon travail</span></summary>
        <div class="nav-links-019">
            @if(\App\Support\ModulesSocietes022::autorise(auth()->user(), 'travail')) <a href="{{ route('travail018.index') }}" @if(request()->routeIs('travail018.*')) aria-current="page" @endif>@include('layouts.icon019b', ['name' => 'tasks'])<span>Tâches · Notifications</span></a> @endif
        </div>
    </details>
    @endif
@endcan
