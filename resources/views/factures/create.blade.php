@extends('layouts.app')
@section('content')
<p><a href="{{ route('factures.index') }}">Retour aux factures</a></p>
<h1>Nouvelle facture</h1>
<p class="muted">Saisissez les montants avec un point décimal, sans espace. Laissez la TVA vide pour appliquer le taux société : {{ $parametres->tva_taux }}.</p>
<form class="form-panel" method="post" action="{{ route('factures.store') }}">
    @csrf
    <div class="field-grid">
        <div class="field"><label for="numero">Numéro *</label><input id="numero" name="numero" maxlength="50" required value="{{ old('numero', $numeroPropose) }}">@error('numero')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="date_facture">Date *</label><input type="date" id="date_facture" name="date_facture" required value="{{ old('date_facture', date('Y-m-d')) }}">@error('date_facture')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="client_id">Client *</label><select id="client_id" name="client_id" required><option value="">Sélectionner un client</option>
            @foreach($clients as $client)<option value="{{ $client->id }}" @selected((string) old('client_id') === (string) $client->id)>{{ $client->code }} — {{ $client->nom }}</option>@endforeach
        </select>@error('client_id')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="origine">Origine *</label><select id="origine" name="origine"><option value="facture" @selected(old('origine', 'facture') === 'facture')>Facture émise</option><option value="reprise_solde" @selected(old('origine') === 'reprise_solde')>Reprise de solde</option></select>@error('origine')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="montant_ht">Montant HT (Ar) *</label><input id="montant_ht" name="montant_ht" inputmode="decimal" required placeholder="100000.00" value="{{ old('montant_ht') }}">@error('montant_ht')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="tva">TVA (Ar)</label><input id="tva" name="tva" inputmode="decimal" placeholder="Automatique si vide" value="{{ old('tva') }}">@error('tva')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="delai_jours">Délai de paiement (jours)</label><input type="number" min="0" max="3650" id="delai_jours" name="delai_jours" placeholder="Défaut : {{ $parametres->delai_client_jours }}" value="{{ old('delai_jours') }}">@error('delai_jours')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="type_service">Type de service</label><input id="type_service" name="type_service" maxlength="100" value="{{ old('type_service') }}">@error('type_service')<small class="field-error">{{ $message }}</small>@enderror</div>
        <div class="field"><label for="periode_facturee">Période facturée</label><input id="periode_facturee" name="periode_facturee" maxlength="60" value="{{ old('periode_facturee') }}">@error('periode_facturee')<small class="field-error">{{ $message }}</small>@enderror</div>
    </div>
    <div class="field"><label for="observations">Observations</label><textarea id="observations" name="observations" rows="3" maxlength="10000">{{ old('observations') }}</textarea>@error('observations')<small class="field-error">{{ $message }}</small>@enderror</div>
    <div class="form-actions"><button type="submit" class="primary">Enregistrer la facture</button><a href="{{ route('factures.index') }}">Annuler</a></div>
</form>
@endsection
