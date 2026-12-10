@extends('layouts.app')
@section('content')
<div class="page-heading"><div><h1>Encaissements</h1><p class="muted">Les paiements rejetés sont exclus des calculs de solde.</p></div>
<div class="heading-actions"><a class="button-link" href="{{ route('encaissements.a-creer') }}">Factures à créer</a>
@can('create', \App\Models\Encaissement::class)<a class="button-link primary" href="{{ route('encaissements.create') }}">Nouvel encaissement</a>@endcan</div></div>
<form class="finance-filters" method="get" action="{{ route('encaissements.index') }}">
<div class="field"><label for="annee">Année</label><input id="annee" type="number" name="annee" min="2000" max="2100" value="{{ $annee }}"></div>
<div class="field"><label for="statut">Statut</label><select name="statut" id="statut"><option value="">Tous</option>
@foreach(['recu_non_depose','depose','credite','rejete'] as $valeur)<option value="{{ $valeur }}" @selected($statut === $valeur)>{{ \App\Support\StatutComptable::encaissement($valeur) }}</option>@endforeach
</select></div><button type="submit">Filtrer</button></form>
<div class="table-scroll"><table><thead><tr><th>Date</th><th>Facture</th><th>Mode</th><th>Référence</th><th>Statut</th><th class="money">Montant</th></tr></thead><tbody>
@forelse($encaissements as $paiement)<tr><td>{{ $paiement->date_encaissement }}</td><td>{{ $paiement->numero_facture ?: 'Sans référence' }}</td>
<td>{{ $paiement->mode_paiement ?: '—' }}</td><td>{{ $paiement->reference ?: '—' }}</td><td><span class="status status-{{ $paiement->statut }}">{{ \App\Support\StatutComptable::encaissement($paiement->statut) }}</span></td>
<td class="money">{{ \App\Support\Montant::afficher($paiement->montant) }}</td></tr>
@empty<tr><td colspan="6">Aucun encaissement pour cette période.</td></tr>@endforelse
</tbody></table></div><div class="pagination-block">{{ $encaissements->links() }}</div>
@endsection
