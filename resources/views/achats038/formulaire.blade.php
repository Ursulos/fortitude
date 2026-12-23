@extends('layouts.app')
@section('title', 'Nouvelle demande d’achat')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <h1>Nouvelle demande d’achat</h1>
    <p class="x28-note">Vous achetez seulement après l’accord de la direction. @if((float) $seuil > 0)Jusqu’à {{ number_format((float) $seuil, 0, ',', ' ') }} MGA, l’accord est immédiat.@endif</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('achats.store') }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label class="x28-large">Que voulez-vous acheter ?<input type="text" name="objet" minlength="3" maxlength="200" value="{{ old('objet') }}" required autofocus></label>
            <label>Combien ça coûte environ (MGA)<input type="text" name="montant_estime" inputmode="decimal" value="{{ old('montant_estime') }}" required></label>
            <label>Urgence<select name="urgence">@foreach($urgences as $k => $l)<option value="{{ $k }}" @selected(old('urgence', 'normale') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type d’achat<select name="categorie">@foreach($categories as $k => $l)<option value="{{ $k }}" @selected(old('categorie', 'autre') === $k)>{{ $l }}</option>@endforeach</select></label>
            @if($agences->isNotEmpty())<label>Agence<select name="agence_id"><option value="">—</option>@foreach($agences as $a)<option value="{{ $a->id }}" @selected((int) old('agence_id', $agenceParDefaut) === (int) $a->id)>{{ $a->nom }}</option>@endforeach</select></label>@endif
            <label>Où acheter (facultatif)<input type="text" name="fournisseur" maxlength="100" value="{{ old('fournisseur') }}"></label>
            <label class="x28-large">Pourquoi (facultatif)<input type="text" name="justification" maxlength="500" value="{{ old('justification') }}"></label>
        </section>
        <p><button type="submit" class="x28-bouton" style="font-size:1.1em;padding:.6em 1.4em">Envoyer la demande</button> <a href="{{ route('achats.index') }}">Annuler</a></p>
    </form>
</main>
@endsection
