@extends('layouts.app')
@section('content')
<h1>Clients</h1><form method="get" class="search"><label for="q">Rechercher un client</label><input id="q" name="q" value="{{ $q }}" placeholder="Nom ou code"><button>Rechercher</button></form>
<div class="table-scroll"><table><thead><tr><th>Code</th><th>Client</th><th>Téléphone</th><th></th></tr></thead><tbody>
@forelse($clients as $client)<tr><td>{{ $client->code }}</td><td>{{ $client->nom }}</td><td>{{ $client->telephone }}</td><td><a href="{{ route('clients.show',$client) }}">Voir</a></td></tr>
@empty<tr><td colspan="4">Aucun client trouvé.</td></tr>@endforelse
</tbody></table></div>{{ $clients->links() }}
@endsection
