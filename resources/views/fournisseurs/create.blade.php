@extends('layouts.app')
@section('content')
<p><a href="{{ route('fournisseurs.index') }}">Retour aux fournisseurs</a></p>
<h1>Nouvelle facture fournisseur</h1>
<p class="muted">Montant TTC en ariary, avec un point décimal, sans séparateur de milliers. Délai par défaut : {{ $parametres->delai_fournisseur_jours }} jours.</p>
<form class="form-panel" method="post" action="{{ route('fournisseurs.store') }}">
    @csrf
    <div class="field-grid">
        <div class="field"><label for="reference">Référence *</label><input id="reference" name="reference" maxlength="60" required value="{{ old('reference') }}">@error('reference')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="fournisseur">Fournisseur *</label><input id="fournisseur" name="fournisseur" maxlength="150" required value="{{ old('fournisseur') }}">@error('fournisseur')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="date_facture">Date de la facture *</label><input type="date" id="date_facture" name="date_facture" required value="{{ old('date_facture', date('Y-m-d')) }}">@error('date_facture')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="montant_ttc">Montant TTC (Ar) *</label><input id="montant_ttc" name="montant_ttc" inputmode="decimal" placeholder="120000.00" required value="{{ old('montant_ttc') }}">@error('montant_ttc')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="delai_jours">Délai de paiement (jours)</label><input id="delai_jours" type="number" min="0" max="3650" name="delai_jours" placeholder="Défaut : {{ $parametres->delai_fournisseur_jours }}" value="{{ old('delai_jours') }}">@error('delai_jours')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="agence_id">Agence</label><select id="agence_id" name="agence_id"><option value="">Aucune</option>
            @foreach($agences as $agence)<option value="{{ $agence->id }}" @selected((string) old('agence_id') === (string) $agence->id)>{{ $agence->code }} — {{ $agence->nom }}</option>@endforeach
        </select>@error('agence_id')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="categorie">Catégorie</label><input id="categorie" name="categorie" maxlength="100" value="{{ old('categorie') }}">@error('categorie')<small class="field-error">{{ $message }}</small>@enderror</div>
    </div>
    <div class="field"><label for="observations">Observations</label><textarea id="observations" name="observations" maxlength="10000" rows="3">{{ old('observations') }}</textarea>@error('observations')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="form-actions"><button class="primary" type="submit">Enregistrer</button><a href="{{ route('fournisseurs.index') }}">Annuler</a></div>
</form>
@endsection
