@extends('layouts.app')
@section('title', $poste === null ? 'Nouveau poste de garde' : 'Modifier le poste')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
@php $v = fn (string $k, $d = '') => old($k, $valeurs[$k] ?? $d); @endphp
<main class="x28-page">
    <h1>{{ $poste === null ? 'Nouveau poste de garde' : 'Modifier le poste' }}</h1>
    <p class="x28-note">Ne saisissez aucun mot de passe ni code d’accès dans les consignes.</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ $poste === null ? route('operations.garde.postes.store') : route('operations.garde.postes.update', $poste->id) }}" class="x28-form">@csrf
        @if($poste !== null) @method('PUT') @endif
        <section class="x28-panel x28-grille">
            @if($poste === null)
                <label>Client<select name="client_id" required><option value="">—</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) $v('client_id') === (int) $c->id)>{{ $c->nom }}</option>@endforeach</select></label>
            @else
                <input type="hidden" name="client_id" value="{{ $poste->client_id }}">
                <p class="x28-large">Client : <strong>{{ $clients->firstWhere('id', $poste->client_id)?->nom }}</strong> (ne se modifie pas)</p>
            @endif
            <label>Site<select name="site_client_id"><option value="">—</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected((int) $v('site_client_id') === (int) $s->id)>{{ $s->client_nom }} · {{ $s->nom }}</option>@endforeach</select></label>
            <label>Contrat<select name="contrat_id"><option value="">—</option>@foreach($contrats as $k)<option value="{{ $k->id }}" @selected((int) $v('contrat_id') === (int) $k->id)>{{ $k->reference }} — {{ $k->objet }}</option>@endforeach</select></label>
            <label>Nom du poste<input type="text" name="nom" maxlength="150" value="{{ $v('nom') }}" required></label>
            <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected($v('type', 'gardiennage') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Effectif requis<input type="number" name="effectif_requis" min="1" max="50" value="{{ $v('effectif_requis', 1) }}" required></label>
            <label class="x28-large">Consignes<textarea name="consignes" rows="4" maxlength="5000">{{ $v('consignes') }}</textarea></label>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer</button> <a href="{{ route('operations.garde.postes') }}">Annuler</a></p>
    </form>
</main>
@endsection
