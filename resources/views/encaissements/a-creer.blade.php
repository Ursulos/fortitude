@extends('layouts.app')
@section('content')
<div class="page-heading"><div><h1>Factures à créer</h1>
<p class="muted">Numéros de paiements non rejetés sans facture correspondante dans la société active.</p></div>
<a class="button-link" href="{{ route('encaissements.index') }}">Retour aux encaissements</a></div>
<div class="table-scroll"><table><thead><tr><th>Numéro attendu</th><th>Première date</th><th>Encaissements</th><th class="money">Total valide</th><th>Action</th></tr></thead><tbody>
@forelse($lignes as $ligne)<tr><td>{{ $ligne->numero_facture }}</td><td>{{ $ligne->premiere_date }}</td><td>{{ $ligne->nombre }}</td>
<td class="money">{{ \App\Support\Montant::afficher($ligne->montant) }}</td><td>
@can('create', \App\Models\Facture::class)<a href="{{ route('factures.create', ['numero' => $ligne->numero_facture]) }}">Créer la facture</a>@else Lecture seule @endcan
</td></tr>@empty<tr><td colspan="5">Aucune facture à créer.</td></tr>@endforelse
</tbody></table></div><div class="pagination-block">{{ $lignes->links() }}</div>
@endsection
