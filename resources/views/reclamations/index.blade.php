@extends('layouts.app')
@section('content')
<div class="page-heading">
  <div><h1>Réclamations clients</h1><p class="muted">Dossiers et échanges de la société active.</p></div>
  @can('create', \App\Models\Reclamation::class)
    <a class="button-link primary" href="{{ route('reclamations.create') }}">Nouvelle réclamation</a>
  @endcan
</div>
<div class="metrics reclamation-stats">
  <article><span>Réclamations enregistrées</span><strong>{{ $totaux->total ?? 0 }}</strong></article>
  <article><span>Ouvertes et en cours</span><strong>{{ $totaux->ouvertes ?? 0 }}</strong></article>
</div>
<form method="get" action="{{ route('reclamations.index') }}" class="search reclamation-filtres">
  <label for="q">Rechercher</label><input id="q" name="q" value="{{ $q }}" maxlength="120" placeholder="Client, motif, facture">
  <label for="statut">Statut</label>
  <select id="statut" name="statut"><option value="">Tous</option>
    @foreach(\App\Support\StatutsReclamation::LIBELLES as $cle => $libelle)
      <option value="{{ $cle }}" @selected($statut === $cle)>{{ $libelle }}</option>
    @endforeach
  </select>
  <button type="submit">Filtrer</button>
  <a href="{{ route('reclamations.index') }}">Réinitialiser</a>
</form>
<div class="table-scroll"><table>
  <thead><tr><th>Date</th><th>Client</th><th>Motif</th><th>Facture</th><th>Statut</th><th></th></tr></thead>
  <tbody>
  @forelse($reclamations as $reclamation)
    <tr>
      <td>{{ $reclamation->date_reclamation }}</td>
      <td>{{ $reclamation->client?->nom ?? 'Client indisponible' }}</td>
      <td>{{ $reclamation->motif ?? 'Non précisé' }}</td>
      <td>{{ $reclamation->facture_numero ?: '—' }}</td>
      <td><span class="reclamation-statut reclamation-{{ $reclamation->statut }}">{{ \App\Support\StatutsReclamation::libelle($reclamation->statut) }}</span></td>
      <td><a href="{{ route('reclamations.show', $reclamation) }}">Consulter</a></td>
    </tr>
  @empty
    <tr><td colspan="6">Aucune réclamation pour ces critères.</td></tr>
  @endforelse
  </tbody>
</table></div>
<div class="pagination-block">{{ $reclamations->links() }}</div>
@endsection
