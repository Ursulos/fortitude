@extends('layouts.app')
@section('content')
    <div class="page-heading">
        <div><h1>Clients</h1><p class="muted">Répertoire de la société active.</p></div>
        <div class="heading-actions">
            @can('import', \App\Models\Client::class)<a class="button-link" href="{{ route('clients.import') }}">Importer CSV</a>@endcan
            @can('create', \App\Models\Client::class)<a class="button-link primary" href="{{ route('clients.create') }}">Nouveau client</a>@endcan
        </div>
    </div>
    <form method="get" action="{{ route('clients.index') }}" class="search">
        <label for="q">Rechercher</label>
        <input id="q" name="q" value="{{ $recherche }}" maxlength="200" placeholder="Nom ou code client">
        <button type="submit">Rechercher</button>
    </form>
    <div class="table-scroll">
        <table>
            <thead><tr><th>Code</th><th>Client</th><th>Téléphone</th><th>Statut</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($clients as $client)
                <tr>
                    <td>{{ $client->code }}</td>
                    <td>{{ $client->nom }}</td>
                    <td>{{ $client->telephone ?: '—' }}</td>
                    <td>{{ $client->actif ? 'Actif' : 'Inactif' }}</td>
                    <td><a href="{{ route('clients.show', $client) }}">Consulter</a></td>
                </tr>
            @empty
                <tr><td colspan="5">Aucun client trouvé pour cette société.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-block">{{ $clients->links() }}</div>
@endsection
