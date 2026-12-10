@extends('layouts.app')
@section('content')
    <p><a href="{{ route('clients.index') }}">Retour aux clients</a></p>
    <h1>Importer des clients</h1>
    <p class="muted">CSV UTF-8, séparateur virgule ou point-virgule, 2 Mo et 1 000 enregistrements maximum.</p>
    <section class="detail-panel">
        <p><strong>Colonnes obligatoires dans cet ordre :</strong></p>
        <code>code;nom;agence_code;telephone;email;observations;actif</code>
        <p><strong>Exemple :</strong></p>
        <pre class="example-csv">code;nom;agence_code;telephone;email;observations;actif
C100;Client fictif;;;contact@example.test;;1</pre>
        <p class="muted">Laissez agence_code vide si aucune agence n'est définie. Statut : 1 = actif, 0 = inactif. Les codes déjà présents sont rejetés ; les autres lignes valides sont enregistrées.</p>
    </section>
    <form class="form-panel" method="post" action="{{ route('clients.import.store') }}" enctype="multipart/form-data">
        @csrf
        <div class="field"><label for="fichier">Fichier CSV *</label>
            <input id="fichier" type="file" name="fichier" required accept=".csv,.txt,text/csv,text/plain">
            @error('fichier')<small class="field-error">{{ $message }}</small>@enderror
        </div>
        <button class="primary" type="submit">Importer les clients</button>
    </form>
@endsection
