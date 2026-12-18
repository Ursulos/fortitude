@extends('layouts.app')
@section('title', 'Enregistrer une alarme')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <h1>Enregistrer une alarme</h1>
    <p class="x28-note">Saisie manuelle d’un signal reçu. Priorité et délai cible de prise en charge sont déterminés par le type d’alarme.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.alarmes.store') }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label>Abonné (site)<select name="abonne_id" required><option value="">—</option>@foreach($abonnes as $a)<option value="{{ $a->id }}" @selected((int) old('abonne_id') === (int) $a->id)>{{ $a->numero_abonne }} — {{ $a->client_nom }} — {{ $a->site_nom }}</option>@endforeach</select></label>
            <label>Type d’alarme<select name="type" required>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type', 'intrusion') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Zone (facultatif)<input type="text" name="zone" maxlength="60" value="{{ old('zone') }}"></label>
            <label>Reçue le<input type="datetime-local" name="recu_le" max="{{ $maintenant }}" value="{{ old('recu_le', $maintenant) }}" required></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer l’alarme</button> <a href="{{ route('operations.alarmes.index') }}">Annuler</a></p>
    </form>
</main>
@endsection
