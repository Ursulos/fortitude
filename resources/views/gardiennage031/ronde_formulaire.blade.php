@extends('layouts.app')
@section('title', $ronde === null ? 'Nouvelle ronde' : 'Modifier la ronde')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $ronde === null ? 'Nouvelle ronde' : 'Modifier la ronde' }}</h1>
    <p class="x28-note">Un point par ligne, au format « libellé | repère » (le repère — code d’étiquette, QR ou NFC — est facultatif). Un point retiré qui a déjà été contrôlé est désactivé et reste lisible dans l’historique.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $ronde === null ? route('operations.garde.rondes.store') : route('operations.garde.rondes.update', $ronde->id) }}" class="x28-form">@csrf
        @if($ronde !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            @if($ronde === null)
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) $v('poste_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            @else
                <input type="hidden" name="poste_id" value="{{ $ronde->poste_id }}">
                <p class="x28-large">Poste : <strong>{{ $postes->firstWhere('id', $ronde->poste_id)?->nom }}</strong> (ne se modifie pas)</p>
            @endif
            <label>Nom de la ronde<input type="text" name="nom" maxlength="150" value="{{ $v('nom') }}" required></label>
            <label>Fréquence attendue (minutes, vide si ponctuelle)<input type="number" name="frequence_min" min="15" max="720" value="{{ $v('frequence_min') }}"></label>
            <label class="x28-large">Consignes<textarea name="consignes" rows="3" maxlength="5000">{{ $v('consignes') }}</textarea></label>
            <label class="x28-large">Points de contrôle<textarea name="points" rows="10" required placeholder="Portail principal | PT-01&#10;Parking visiteurs | PT-02&#10;Local technique">{{ $v('points') }}</textarea></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.rondes') }}">Annuler</a></p>
    </form>
</main>
@endsection
