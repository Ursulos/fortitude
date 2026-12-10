@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<p><a href="{{ route('contrats.index') }}">Retour aux contrats</a></p>
<h1>Nouveau contrat client</h1>
<p class="muted">Création en brouillon. Le montant HT est une estimation par période, indépendante des factures et du CA signé V2.</p>
@if($errors->any())<div class="crm-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<form method="post" action="{{ route('contrats.store') }}" class="crm-form">@csrf
<label>Référence du contrat<input required name="reference" maxlength="60" value="{{ old('reference') }}"></label>
<label>Objet / prestation<input required name="objet" maxlength="200" value="{{ old('objet') }}"></label>
<label>Client<select name="client_id" required><option value="">Sélectionner</option>@foreach($clients as $client)<option value="{{ $client->id }}" @selected((string)old('client_id')===(string)$client->id)>{{ $client->code }} — {{ $client->nom }}</option>@endforeach</select></label>
<label>Site client (facultatif)<select name="site_client_id"><option value="">Aucun</option>@foreach($sites as $site)<option value="{{ $site->id }}" @selected((string)old('site_client_id')===(string)$site->id)>{{ $site->nom }} · client #{{ $site->client_id }}</option>@endforeach</select><small>Le site doit appartenir au client sélectionné.</small></label>
<label>Proforma validée V2 (facultatif)<select name="proforma_id"><option value="">Aucune</option>@foreach($proformas as $proforma)<option value="{{ $proforma->id }}" @selected((string)old('proforma_id')===(string)$proforma->id)>{{ $proforma->numero_proforma ?: 'Proforma #'.$proforma->id }} · {{ $proforma->date_validation }} · client #{{ $proforma->client_id }}</option>@endforeach</select></label>
<label>Opportunité CRM (facultatif)<select name="opportunite_id"><option value="">Aucune</option>@foreach($opportunites as $opportunite)<option value="{{ $opportunite->id }}" @selected((string)old('opportunite_id')===(string)$opportunite->id)>{{ $opportunite->titre }}</option>@endforeach</select></label>
<label>Début du contrat<input type="date" name="date_debut" required value="{{ old('date_debut') }}"></label>
<label>Fin du contrat (facultatif)<input type="date" name="date_fin" value="{{ old('date_fin') }}"></label>
<label>Périodicité<select name="periodicite" required>@foreach(['mensuel'=>'Mensuelle','trimestriel'=>'Trimestrielle','semestriel'=>'Semestrielle','annuel'=>'Annuelle'] as $valeur=>$libelle)<option value="{{ $valeur }}" @selected(old('periodicite','mensuel')===$valeur)>{{ $libelle }}</option>@endforeach</select></label>
<label>Montant prévisionnel HT par période (Ar)<input type="number" min="0.01" max="9999999999999.99" step="0.01" name="montant_ht_previsionnel" required value="{{ old('montant_ht_previsionnel') }}"></label>
<label>Observations<textarea name="notes" maxlength="5000">{{ old('notes') }}</textarea></label>
<button type="submit">Enregistrer en brouillon</button>
</form>
@endsection
