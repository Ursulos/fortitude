@extends('layouts.app')
@section('content')
    <p><a href="{{ route('clients.index') }}">Retour à la liste</a></p>
    <div class="page-heading">
        <a class="button-link primary" href="{{ route('clients.360', $client) }}">Ouvrir la fiche client 360°</a>
        <div><h1>{{ $client->nom }}</h1><p class="muted">Fiche client · {{ $client->code }}</p></div>
        @can('update', $client)
            <a class="button-link primary" href="{{ route('clients.edit', $client) }}">Modifier le client</a>
        @endcan
    </div>
    <section class="detail-panel">
        <dl class="detail-list">
            <dt>Code</dt><dd>{{ $client->code }}</dd>
            <dt>Téléphone</dt><dd>{{ $client->telephone ?: 'Non renseigné' }}</dd>
            <dt>E-mail</dt><dd>{{ $client->email ?: 'Non renseigné' }}</dd>
            <dt>Statut</dt><dd>{{ $client->actif ? 'Actif' : 'Inactif' }}</dd>
            <dt>Observations</dt><dd class="pre-wrap">{{ $client->observations ?: 'Aucune' }}</dd>
        </dl>
    </section>
@endsection
