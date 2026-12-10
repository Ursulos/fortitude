@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div>
        <h1>Tableau de bord</h1>
        <p class="muted">Situation de la société active — {{ $annee }}</p>
    </div>
</div>
<section class="metrics metrics-finance" aria-label="Indicateurs">
    <article><span>Clients</span><strong>{{ $clients }}</strong></article>
    @if($indicateurs !== null)
        <article><span>Facturé TTC {{ $annee }}</span><strong>{{ \App\Support\Montant::afficher($indicateurs['facture_ttc']) }}</strong><small>Hors reprises de solde</small></article>
        <article><span>Encaissements {{ $annee }}</span><strong>{{ \App\Support\Montant::afficher($indicateurs['encaisse']) }}</strong><small>Hors rejets</small></article>
        <article><span>Factures en retard</span><strong>{{ \App\Support\Montant::afficher($indicateurs['retard']) }}</strong><small>Solde positif, toutes années</small></article>
    @else
        <article><span>Finance</span><strong>Accès limité</strong></article>
    @endif
</section>
@if($indicateurs !== null)
<section class="dashboard-shortcuts">
    <h2>Accès rapides</h2>
    <div class="heading-actions"><a class="button-link" href="{{ route('factures.index') }}">Journal des factures</a>
    <a class="button-link" href="{{ route('encaissements.index') }}">Journal des encaissements</a>
    <a class="button-link" href="{{ route('encaissements.a-creer') }}">Factures à créer</a>
    <a class="button-link" href="{{ route('avoirs.index') }}">Avoirs</a></div>
</section>
@endif
@can('viewAny', \App\Models\RecouvrementDossier::class)
<section class="dashboard-shortcuts">
    <h2>Recouvrement</h2>
    <div class="heading-actions">
        <a class="button-link primary" href="{{ route('recouvrement.index') }}">Situation des clients</a>
        <a class="button-link" href="{{ route('recouvrement.index', ['suivi' => 'relance']) }}">Relances à faire</a>
        <a class="button-link" href="{{ route('recouvrement.rapport') }}">Compte rendu journalier</a>
    </div>
</section>
@endcan
@endsection
