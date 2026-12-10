@extends('layouts.app')
@section('content')
    <div class="page-heading">
        <div><h1>Clients</h1><p class="muted">Répertoire de la société active, avec rattachement aux agences.</p></div>
        <div class="heading-actions">
            <a class="button-link" href="{{ route('agences019.index') }}">Gérer les agences</a>
            @can('import', \App\Models\Client::class)<a class="button-link" href="{{ route('clients.import') }}">Importer CSV</a>@endcan
            @can('create', \App\Models\Client::class)<a class="button-link primary" href="{{ route('clients.create') }}">Nouveau client</a>@endcan
        </div>
    </div>
    <details class="ft-accordion-020h ft-filters-020h" @if(trim((string) $recherche) !== '' || $filtreAgence !== null) open @endif>
        <summary class="ft-accordion-summary-020h">Recherche et filtres @if(trim((string) $recherche) !== '' || $filtreAgence !== null)<small>Filtres actifs</small>@endif</summary>
        <div class="ft-accordion-body-020h"><form method="get" action="{{ route('clients.index') }}" class="search filters-019">
        <div class="field"><label for="q">Rechercher</label>
            <input id="q" name="q" value="{{ $recherche }}" maxlength="200" placeholder="Nom ou code client"></div>
        <div class="field"><label for="agence_id">Agence</label>
            <select name="agence_id" id="agence_id">
                <option value="">Toutes les agences</option>
                @foreach($agences as $agence)
                    <option value="{{ $agence->id }}" @selected($filtreAgence === (int) $agence->id)>{{ $agence->code }} — {{ $agence->nom ?: 'Sans libellé' }}@if(! $agence->actif) (inactive)@endif</option>
                @endforeach
            </select></div>
        <button type="submit">Filtrer</button>
        <a href="{{ route('clients.index') }}">Réinitialiser</a>
    </form></div>
    </details>
    @error('agence_id')<p class="field-error">{{ $message }}</p>@enderror
    <div class="table-scroll">
        <table>
            <thead><tr><th>Code</th><th>Client</th><th>Agence</th><th>Téléphone</th><th>Statut</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($clients as $client)
                <tr>
                    <td>{{ $client->code }}</td>
                    <td>{{ $client->nom }}</td>
                    <td>{{ $client->agence_code ? $client->agence_code.' — '.($client->agence_nom ?: 'Sans libellé') : 'Sans agence' }}</td>
                    <td>{{ $client->telephone ?: '—' }}</td>
                    <td>{{ $client->actif ? 'Actif' : 'Inactif' }}</td>
                    <td><a href="{{ route('clients.show', $client) }}">Consulter</a></td>
                </tr>
            @empty
                <tr><td colspan="6">Aucun client trouvé pour ces filtres.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-block">{{ $clients->links() }}</div>
@endsection
