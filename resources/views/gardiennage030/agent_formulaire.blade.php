@extends('layouts.app')
@section('title', $agent === null ? 'Nouvel agent' : 'Modifier l’agent')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $agent === null ? 'Nouvel agent' : 'Modifier l’agent' }}</h1>
    <p class="x28-note">Données minimales : aucune pièce d’identité ni information de paie n’est enregistrée ici.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $agent === null ? route('operations.garde.agents.store') : route('operations.garde.agents.update', $agent->id) }}" class="x28-form">@csrf
        @if($agent !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            <label>Matricule<input type="text" name="matricule" maxlength="30" value="{{ $v('matricule') }}" required></label>
            <label>Nom<input type="text" name="nom" maxlength="100" value="{{ $v('nom') }}" required></label>
            <label>Prénom<input type="text" name="prenom" maxlength="100" value="{{ $v('prenom') }}" required></label>
            <label>Téléphone<input type="text" name="telephone" maxlength="40" value="{{ $v('telephone') }}"></label>
            <label>Compte utilisateur (facultatif)<select name="user_id"><option value="">—</option>@foreach($utilisateurs as $u)<option value="{{ $u->id }}" @selected((int) $v('user_id') === (int) $u->id)>{{ $u->nom }}</option>@endforeach</select></label>
            <label>Qualification (ex. SSIAP 1, SST)<input type="text" name="qualification" maxlength="200" value="{{ $v('qualification') }}"></label>
            <label>Habilitation valable jusqu’au<input type="date" name="habilitation_jusqu_au" value="{{ $v('habilitation_jusqu_au') }}"></label>
            <label>Date d’entrée<input type="date" name="date_entree" value="{{ $v('date_entree') }}" required></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="500" value="{{ $v('observations') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.agents') }}">Annuler</a></p>
    </form>
</main>
@endsection
