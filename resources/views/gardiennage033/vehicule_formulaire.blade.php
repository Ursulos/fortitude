@extends('layouts.app')
@section('title', $vehicule === null ? 'Nouveau véhicule' : 'Modifier le véhicule')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $vehicule === null ? 'Nouveau véhicule' : 'Modifier le véhicule' }}</h1>
    <p class="x28-note">Renseignez les échéances : un véhicule dont l’assurance ou la visite technique est échue ne peut plus sortir.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $vehicule === null ? route('operations.garde.vehicules.store') : route('operations.garde.vehicules.update', $vehicule->id) }}" class="x28-form">@csrf
        @if($vehicule !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            <label>Immatriculation<input type="text" name="immatriculation" maxlength="20" value="{{ $v('immatriculation') }}" required></label>
            <label>Libellé (ex. Pick-up patrouille 1)<input type="text" name="libelle" maxlength="100" value="{{ $v('libelle') }}" required></label>
            <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected($v('type') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Kilométrage actuel<input type="number" name="kilometrage" min="0" max="2000000" value="{{ $v('kilometrage', 0) }}" required></label>
            <label>Assurance valable jusqu’au<input type="date" name="assurance_jusqu_au" value="{{ $v('assurance_jusqu_au') }}"></label>
            <label>Visite technique valable jusqu’au<input type="date" name="visite_technique_jusqu_au" value="{{ $v('visite_technique_jusqu_au') }}"></label>
            <label>Prochain entretien le<input type="date" name="entretien_prevu_le" value="{{ $v('entretien_prevu_le') }}"></label>
            <label>Prochain entretien à (km)<input type="number" name="entretien_prevu_km" min="0" max="2000000" value="{{ $v('entretien_prevu_km') }}"></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="500" value="{{ $v('observations') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.vehicules') }}">Annuler</a></p>
    </form>
</main>
@endsection
