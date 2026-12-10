@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<h1>Contrats et échéances prévisionnelles</h1>
<p class="muted">Ces échéances sont un outil de préparation. Elles ne sont ni des factures émises, ni du chiffre d'affaires signé additionnel.</p>
@can('create', \App\Models\ContratClient::class)
<p><a href="{{ route('contrats.create') }}">Créer un contrat</a></p>
@endcan
<section class="detail-panel"><h2>Contrats</h2><div class="table-scroll"><table><thead><tr><th>Référence</th><th>Client</th><th>État</th><th>Périodicité</th><th>Montant HT par période</th><th>Fin</th></tr></thead><tbody>
@forelse($contrats as $contrat)<tr><td><a href="{{ route('contrats.show', $contrat) }}">{{ $contrat->reference }}</a></td><td>{{ $references[$contrat->client_id] ?? 'Client absent' }}</td><td>{{ $contrat->statut }}</td><td>{{ $contrat->periodicite }}</td><td>{{ \App\Support\Montant::afficher($contrat->montant_ht_previsionnel) }}</td><td>{{ $contrat->date_fin ?: 'Non renseignée' }}</td></tr>
@empty<tr><td colspan="6">Aucun contrat.</td></tr>@endforelse
</tbody></table></div>{{ $contrats->links() }}</section>
<section class="detail-panel"><h2>Échéances à préparer</h2><div class="table-scroll"><table><thead><tr><th>Date</th><th>Contrat</th><th>Période</th><th>Prévision HT</th><th>État</th></tr></thead><tbody>
@forelse($echeances as $echeance)<tr><td>{{ $echeance->date_prevue }}</td><td><a href="{{ route('contrats.show', $echeance->contrat_id) }}">Contrat #{{ $echeance->contrat_id }}</a></td><td>{{ $echeance->date_debut_periode }} au {{ $echeance->date_fin_periode }}</td><td>{{ \App\Support\Montant::afficher($echeance->montant_ht_previsionnel) }}</td><td>{{ str_replace('_', ' ', $echeance->statut) }}</td></tr>
@empty<tr><td colspan="5">Aucune échéance planifiée.</td></tr>@endforelse
</tbody></table></div></section>
@endsection
