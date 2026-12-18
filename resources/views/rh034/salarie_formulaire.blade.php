@extends('layouts.app')
@section('title', $salarie === null ? 'Nouveau dossier' : 'Modifier le dossier')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $salarie === null ? 'Nouveau dossier' : 'Modifier le dossier' }}</h1>
    <p class="x28-note">Ne saisissez ni salaire, ni numéro de pièce d’identité, ni information de santé ou de famille.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $salarie === null ? route('rh.salaries.store') : route('rh.salaries.update', $salarie->id) }}" class="x28-form">@csrf
        @if($salarie !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            <label>Matricule<input type="text" name="matricule" maxlength="30" value="{{ $v('matricule') }}" required></label>
            <label>Nom<input type="text" name="nom" maxlength="100" value="{{ $v('nom') }}" required></label>
            <label>Prénom<input type="text" name="prenom" maxlength="100" value="{{ $v('prenom') }}" required></label>
            <label>Fonction<input type="text" name="fonction" maxlength="150" value="{{ $v('fonction') }}" required></label>
            <label>Type de contrat<select name="type_contrat">@foreach($types as $k => $l)<option value="{{ $k }}" @selected($v('type_contrat') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Date d’entrée<input type="date" name="date_entree" value="{{ $v('date_entree') }}" required></label>
            <label>Fin de contrat (CDD, essai, stage)<input type="date" name="date_fin_contrat" value="{{ $v('date_fin_contrat') }}"></label>
            <label>Droit annuel de congés (jours ouvrables)<input type="number" name="conges_annuels_jours" min="0" max="60" value="{{ $v('conges_annuels_jours', 30) }}" required></label>
            <label>Téléphone professionnel<input type="text" name="telephone" maxlength="40" value="{{ $v('telephone') }}"></label>
            <label>E-mail professionnel<input type="email" name="email" maxlength="150" value="{{ $v('email') }}"></label>
            <label>Compte utilisateur lié (facultatif)<select name="user_id"><option value="">—</option>@foreach($utilisateurs as $u)<option value="{{ $u->id }}" @selected((string) $v('user_id') === (string) $u->id)>{{ $u->nom }}</option>@endforeach</select></label>
            <label>Agent de sécurité lié (facultatif)<select name="agent_id"><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((string) $v('agent_id') === (string) $a->id)>{{ $a->matricule }} — {{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="500" value="{{ $v('observations') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('rh.salaries') }}">Annuler</a></p>
    </form>
</main>
@endsection
