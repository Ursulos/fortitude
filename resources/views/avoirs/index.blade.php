@extends('layouts.app')
@section('content')
<div class="page-heading"><div><h1>Avoirs</h1><p class="muted">Avoirs sur facture et crédits globaux par client.</p></div>
@can('create', \App\Models\Avoir::class)<a class="button-link primary" href="{{ route('avoirs.create') }}">Nouvel avoir</a>@endcan</div>
<form class="finance-filters" method="get" action="{{ route('avoirs.index') }}">
<div class="field"><label for="du">Du</label><input type="date" id="du" name="du" value="{{ $du }}"></div>
<div class="field"><label for="au">Au</label><input type="date" id="au" name="au" value="{{ $au }}">@error('au')<small class="field-error">{{ $message }}</small>@enderror</div>
<button type="submit">Appliquer</button><a href="{{ route('avoirs.index') }}">Tout afficher</a></form>
<h2>Avoirs effectués par client</h2>
<div class="table-scroll"><table><thead><tr><th>Client</th><th>Nombre</th><th>Dernier avoir</th><th class="money">Total</th></tr></thead><tbody>
@forelse($synthese as $client)<tr><td>{{ $client->client_nom ?? 'Client inconnu' }}</td><td>{{ $client->nombre }}</td><td>{{ $client->dernier_avoir }}</td><td class="money">{{ \App\Support\Montant::afficher($client->total) }}</td></tr>
@empty<tr><td colspan="4">Aucun avoir pour cette période.</td></tr>@endforelse
</tbody></table></div>
<h2>Journal des avoirs</h2>
<div class="table-scroll"><table><thead><tr><th>Numéro</th><th>Date</th><th>Client</th><th>Type</th><th>Motif</th><th class="money">Montant</th></tr></thead><tbody>
@forelse($avoirs as $avoir)<tr><td>{{ $avoir->numero }}</td><td>{{ $avoir->date_avoir }}</td><td>{{ $avoir->client_nom ?? '—' }}</td>
<td>{{ $avoir->facture_numero === null ? 'Global' : 'Sur facture '.$avoir->facture_numero }}</td><td>{{ $avoir->motif ?: '—' }}</td>
<td class="money">{{ \App\Support\Montant::afficher($avoir->montant) }}</td></tr>
@empty<tr><td colspan="6">Aucun avoir enregistré.</td></tr>@endforelse
</tbody></table></div><div class="pagination-block">{{ $avoirs->links() }}</div>
@endsection
