@extends('layouts.app')
@section('content')
<div class="page-heading"><div><h1>Nouvelle réclamation</h1><p class="muted">La réclamation sera créée au statut « Ouverte ».</p></div>
<a class="button-link" href="{{ route('reclamations.index') }}">Retour à la liste</a></div>
<form class="form-panel" method="post" action="{{ route('reclamations.store') }}">
 @csrf
 <div class="field-grid">
   <div class="field"><label for="client_id">Client *</label>
     <select id="client_id" name="client_id" required><option value="">Sélectionnez un client</option>
     @foreach($clients as $client)
       <option value="{{ $client->id }}" @selected((string) old('client_id', $clientId) === (string) $client->id)>{{ $client->code }} — {{ $client->nom }}</option>
     @endforeach</select>
     @error('client_id')<small class="field-error">{{ $message }}</small>@enderror
   </div>
   <div class="field"><label for="date_reclamation">Date de la réclamation *</label>
     <input type="date" id="date_reclamation" name="date_reclamation" required value="{{ old('date_reclamation', now()->toDateString()) }}">
     @error('date_reclamation')<small class="field-error">{{ $message }}</small>@enderror
   </div>
   <div class="field"><label for="facture_numero">Numéro de facture, si concerné</label>
     <input id="facture_numero" name="facture_numero" maxlength="50" value="{{ old('facture_numero') }}">
     @error('facture_numero')<small class="field-error">{{ $message }}</small>@enderror
   </div>
   <div class="field"><label for="motif">Motif *</label>
     <input id="motif" name="motif" maxlength="200" required value="{{ old('motif') }}">
     @error('motif')<small class="field-error">{{ $message }}</small>@enderror
   </div>
 </div>
 <div class="field"><label for="observations">Observations</label>
   <textarea id="observations" name="observations" rows="5" maxlength="10000">{{ old('observations') }}</textarea>
   @error('observations')<small class="field-error">{{ $message }}</small>@enderror
 </div>
 <div class="form-actions"><button type="submit" class="primary">Enregistrer la réclamation</button></div>
</form>
@endsection
