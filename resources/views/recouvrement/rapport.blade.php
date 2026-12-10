@extends('layouts.app')
@section('content')
<p><a href="{{ route('recouvrement.index') }}">Retour au recouvrement</a></p>
<div class="page-heading"><div><h1>Compte rendu journalier</h1><p class="muted">Actions de recouvrement enregistrées pour une date donnée.</p></div></div>
<form method="get" class="finance-filters"><div class="field"><label for="date">Date</label><input id="date" type="date" name="date" value="{{ $date }}" required></div><button type="submit">Afficher</button></form>
<p>{{ $actions->total() }} action(s) le {{ \Carbon\Carbon::parse($date)->format('d/m/Y') }}.</p>
<div class="table-scroll"><table><thead><tr><th>Client</th><th>Canal</th><th>Compte rendu</th><th>Auteur</th></tr></thead><tbody>
@forelse($actions as $action)
<tr><td><a href="{{ route('recouvrement.show', $action->client_id) }}">{{ $action->client_nom }}</a><div class="muted">{{ $action->code }}</div></td>
<td>{{ $action->canal ?: '—' }}</td><td class="pre-wrap">{{ $action->commentaire }}</td><td>{{ $action->auteur ?: 'Non renseigné' }}</td></tr>
@empty<tr><td colspan="4">Aucune action enregistrée pour cette date.</td></tr>@endforelse
</tbody></table></div>
<div class="pagination-block">{{ $actions->links() }}</div>
@endsection
