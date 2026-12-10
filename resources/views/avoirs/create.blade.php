@extends('layouts.app')
@section('content')
<p><a href="{{ route('avoirs.index') }}">Retour aux avoirs</a></p><h1>Nouvel avoir</h1>
<p class="muted">Pour un avoir sur facture, indiquez le numéro de facture. Pour un avoir global, laissez ce champ vide et choisissez un client.</p>
<form class="form-panel" method="post" action="{{ route('avoirs.store') }}">@csrf
<div class="field-grid">
    <div class="field"><label for="numero">Numéro d'avoir *</label><input id="numero" name="numero" maxlength="50" required value="{{ old('numero') }}">@error('numero')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="date_avoir">Date *</label><input type="date" id="date_avoir" name="date_avoir" required value="{{ old('date_avoir', date('Y-m-d')) }}">@error('date_avoir')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="facture_numero">Facture liée (si sur facture)</label><input id="facture_numero" name="facture_numero" list="factures" maxlength="50" value="{{ old('facture_numero') }}"><datalist id="factures">
    @foreach($factures as $facture)<option value="{{ $facture->numero }}">{{ $facture->date_facture }}</option>@endforeach</datalist>@error('facture_numero')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="client_id">Client (obligatoire si global)</label><select id="client_id" name="client_id"><option value="">Choisir un client</option>
    @foreach($clients as $client)<option value="{{ $client->id }}" @selected((string) old('client_id') === (string) $client->id)>{{ $client->code }} — {{ $client->nom }}</option>@endforeach</select>
    @error('client_id')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="montant">Montant (Ar) *</label><input id="montant" name="montant" inputmode="decimal" required value="{{ old('montant') }}" placeholder="10000.00">@error('montant')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="field"><label for="motif">Motif</label><input id="motif" name="motif" maxlength="150" value="{{ old('motif') }}">@error('motif')<small class="field-error">{{ $message }}</small>@enderror</div>
</div>
<div class="field"><label for="observations">Observations</label><textarea id="observations" name="observations" rows="3" maxlength="10000">{{ old('observations') }}</textarea>@error('observations')<small class="field-error">{{ $message }}</small>@enderror</div>
<div class="form-actions"><button type="submit" class="primary">Enregistrer l'avoir</button><a href="{{ route('avoirs.index') }}">Annuler</a></div>
</form>
@endsection
