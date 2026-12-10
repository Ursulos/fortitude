@extends('layouts.app')
@section('content')
<div class="page-heading"><div><h1>Importer les écritures financières</h1><p class="muted">Société active uniquement. Import contrôlé, sans remplacement de données.</p></div></div>
<p class="muted">Ordre recommandé : factures, encaissements, puis avoirs. Un encaissement peut néanmoins précéder sa facture.</p>
@if($errors->any())
    <div class="field-error" role="alert"><strong>Import non effectué.</strong><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>
@endif
<form class="form-panel" method="post" action="{{ route('imports-financiers.charger') }}" enctype="multipart/form-data">
    @csrf
    <div class="field"><label for="type">Type de fichier</label>
        <select id="type" name="type" required>
            <option value="factures" @selected(old('type') === 'factures')>Factures et reprises Sage</option>
            <option value="encaissements" @selected(old('type') === 'encaissements')>Encaissements</option>
            <option value="avoirs" @selected(old('type') === 'avoirs')>Avoirs</option>
        </select></div>
    <div class="field"><label for="fichier">Fichier CSV (UTF-8, 2 Mo maximum, 500 lignes)</label>
        <input type="file" id="fichier" name="fichier" accept=".csv,text/csv" required>
        <small>Point décimal, dates AAAA-MM-JJ, délimiteur point-virgule conseillé. Colonnes obligatoires dans l'ordre du modèle.</small></div>
    <button class="primary" type="submit">Prévisualiser sans importer</button>
</form>
<h2>Modèles CSV</h2>
<ul>
    <li><a href="{{ asset('modeles/fortitude_factures.csv') }}" download>Modèle factures</a></li>
    <li><a href="{{ asset('modeles/fortitude_encaissements.csv') }}" download>Modèle encaissements</a></li>
    <li><a href="{{ asset('modeles/fortitude_avoirs.csv') }}" download>Modèle avoirs</a></li>
</ul>
<p class="muted">Les clients doivent déjà exister. Les avoirs liés exigent une facture existante. Les références d'encaissement doivent être uniques par société pour cet import.</p>
@endsection
