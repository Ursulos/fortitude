@extends('layouts.app')
@section('content')
<p><a href="{{ route('encaissements.index') }}">Retour aux encaissements</a></p>
<h1>Nouvel encaissement</h1>
<p class="muted">Un paiement peut être enregistré avant la création de sa facture. Le numéro doit correspondre exactement à celui de la future facture.</p>
<form class="form-panel" method="post" action="{{ route('encaissements.store') }}">@csrf
<div class="field-grid">
    <div class="field"><label for="date_encaissement">Date *</label><input type="date" id="date_encaissement" name="date_encaissement" value="{{ old('date_encaissement', date('Y-m-d')) }}" required>@error('date_encaissement')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="numero_facture">Numéro de facture</label><input id="numero_facture" name="numero_facture" maxlength="50" value="{{ old('numero_facture', $numeroPropose) }}">@error('numero_facture')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="montant">Montant (Ar) *</label><input id="montant" name="montant" inputmode="decimal" placeholder="50000.00" value="{{ old('montant') }}" required>@error('montant')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="statut">Statut *</label><select id="statut" name="statut">
    @foreach(['recu_non_depose','depose','credite','rejete'] as $valeur)<option value="{{ $valeur }}" @selected(old('statut', 'recu_non_depose') === $valeur)>{{ \App\Support\StatutComptable::encaissement($valeur) }}</option>@endforeach</select>@error('statut')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="mode_paiement">Mode de paiement</label><input id="mode_paiement" name="mode_paiement" maxlength="60" value="{{ old('mode_paiement') }}">@error('mode_paiement')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="compte_id">Compte</label><select id="compte_id" name="compte_id"><option value="">Sans compte</option>@foreach($comptes as $compte)<option value="{{ $compte->id }}" @selected((string) old('compte_id') === (string) $compte->id)>{{ $compte->libelle }}</option>@endforeach</select>@error('compte_id')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="reference">Référence paiement</label><input id="reference" name="reference" maxlength="100" value="{{ old('reference') }}">@error('reference')<small class="field-error">{{ $message }}</small>@enderror</div>
</div>
<div class="field"><label for="observations">Observations</label><textarea id="observations" name="observations" rows="3" maxlength="10000">{{ old('observations') }}</textarea>@error('observations')<small class="field-error">{{ $message }}</small>@enderror</div>
<div class="form-actions"><button type="submit" class="primary">Enregistrer</button><a href="{{ route('encaissements.index') }}">Annuler</a></div></form>
@endsection
