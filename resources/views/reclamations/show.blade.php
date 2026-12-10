@extends('layouts.app')
@section('content')
<div class="page-heading">
  <div><h1>Réclamation n° {{ $reclamation->id }}</h1><p class="muted">Ouverte le {{ $reclamation->date_reclamation }}</p></div>
  <a class="button-link" href="{{ route('reclamations.index') }}">Retour à la liste</a>
</div>
<section class="detail-panel">
  <h2>Informations du dossier</h2>
  <dl class="detail-list">
    <dt>Client</dt><dd><a href="{{ route('clients.show', $reclamation->client_id) }}">{{ $reclamation->client?->nom ?? 'Client indisponible' }}</a></dd>
    <dt>Motif</dt><dd>{{ $reclamation->motif ?: 'Non précisé' }}</dd>
    <dt>Facture concernée</dt><dd>{{ $reclamation->facture_numero ?: 'Non renseignée' }}</dd>
    <dt>Statut</dt><dd><span class="reclamation-statut reclamation-{{ $reclamation->statut }}">{{ \App\Support\StatutsReclamation::libelle($reclamation->statut) }}</span></dd>
    <dt>Observations</dt><dd class="pre-wrap">{{ $reclamation->observations ?: 'Aucune' }}</dd>
  </dl>
</section>
@can('update', $reclamation)
<section class="form-panel">
  <h2>Modifier le statut</h2>
  <form method="post" action="{{ route('reclamations.statut', $reclamation) }}" class="reclamation-inline-form">
    @csrf @method('PUT')
    <label for="statut">Statut du dossier</label>
    <select name="statut" id="statut" required>
      @foreach(\App\Support\StatutsReclamation::LIBELLES as $cle => $libelle)
        <option value="{{ $cle }}" @selected(old('statut', $reclamation->statut) === $cle)>{{ $libelle }}</option>
      @endforeach
    </select>
    <button type="submit">Enregistrer</button>
  </form>
  @error('statut')<small class="field-error">{{ $message }}</small>@enderror
</section>
@endcan
<section class="detail-panel">
  <h2>Historique des échanges</h2>
  <div class="table-scroll"><table>
    <thead><tr><th>Date et heure</th><th>Canal</th><th>Compte rendu</th></tr></thead>
    <tbody>
      @forelse($reclamation->echanges as $echange)
        <tr><td>{{ $echange->date_echange }}</td><td>{{ \App\Support\StatutsReclamation::libelleEchange($echange->type_echange) }}</td>
        <td class="pre-wrap">{{ $echange->contenu }}</td></tr>
      @empty
        <tr><td colspan="3">Aucun échange enregistré.</td></tr>
      @endforelse
    </tbody>
  </table></div>
</section>
@can('ajouterEchange', $reclamation)
<section class="form-panel">
  <h2>Ajouter un échange</h2>
  <form method="post" action="{{ route('reclamations.echanges.store', $reclamation) }}" class="reclamation-form">
    @csrf
    <div class="field-grid">
      <div class="field"><label for="date_echange">Date et heure *</label>
        <input type="datetime-local" name="date_echange" id="date_echange" required value="{{ old('date_echange', now()->format('Y-m-d\TH:i')) }}">
        @error('date_echange')<small class="field-error">{{ $message }}</small>@enderror</div>
      <div class="field"><label for="type_echange">Canal *</label>
        <select id="type_echange" name="type_echange" required>
          @foreach(\App\Support\StatutsReclamation::TYPES_ECHANGE as $cle => $libelle)
          <option value="{{ $cle }}" @selected(old('type_echange') === $cle)>{{ $libelle }}</option>
          @endforeach
        </select>
        @error('type_echange')<small class="field-error">{{ $message }}</small>@enderror</div>
    </div>
    <div class="field"><label for="contenu">Compte rendu de l'échange *</label>
      <textarea id="contenu" name="contenu" rows="5" maxlength="10000" required>{{ old('contenu') }}</textarea>
      @error('contenu')<small class="field-error">{{ $message }}</small>@enderror
    </div>
    <button class="primary" type="submit">Ajouter à l'historique</button>
  </form>
</section>
@endcan
@endsection
