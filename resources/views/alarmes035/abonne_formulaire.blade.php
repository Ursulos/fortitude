@extends('layouts.app')
@section('title', 'Nouvel abonné')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <h1>Nouvel abonné de la télésurveillance</h1>
    <p class="x28-note">Un abonné est un site client déjà enregistré. Le mot de passe verbal et les contacts d’urgence se renseignent sur la fiche, après la création.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.alarmes.abonnes.store') }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label>Site client<select name="site_client_id" required><option value="">—</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) old('site_client_id') === (int) $s->id)>{{ $s->client_nom }} — {{ $s->nom }} ({{ $s->ville }})</option>@endforeach</select></label>
            <label>Numéro d’abonné<input type="text" name="numero_abonne" maxlength="30" value="{{ old('numero_abonne') }}" required></label>
            <label>Contrat (facultatif)<select name="contrat_id"><option value="">—</option>@foreach($contrats as $c)<option value="{{ $c->id }}" @selected((int) old('contrat_id') === (int) $c->id)>{{ $c->reference }}</option>@endforeach</select></label>
            <label>Référence du transmetteur<input type="text" name="transmetteur_reference" maxlength="80" value="{{ old('transmetteur_reference') }}"></label>
            <label class="x28-large">Consignes pour l’opérateur (non sensibles)<input type="text" name="consignes_operateur" maxlength="1000" value="{{ old('consignes_operateur') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Créer l’abonné</button> <a href="{{ route('operations.alarmes.abonnes') }}">Annuler</a></p>
    </form>
</main>
@endsection
