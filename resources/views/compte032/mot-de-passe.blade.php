@extends('layouts.app')
@section('title', 'Mon mot de passe')
@section('content')
<div class="page-heading"><div><h1>Mon mot de passe</h1>
@if($obligatoire)<p class="muted"><strong>Votre mot de passe est temporaire :</strong> vous devez le remplacer avant de continuer.</p>@endif
</div></div>
@if($errors->any())<div role="alert" class="flash-error">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
<section class="detail-panel" style="max-width:36rem">
<form method="post" action="{{ route('compte032.mot-de-passe.maj') }}" class="form-panel">
@csrf @method('PUT')
<div class="field"><label for="m032-actuel">Mot de passe actuel</label><input id="m032-actuel" type="password" name="mot_de_passe_actuel" required autocomplete="current-password"></div>
<div class="field"><label for="m032-nouveau">Nouveau mot de passe (12 caractères minimum, avec lettres et chiffres)</label><input id="m032-nouveau" type="password" name="mot_de_passe" required minlength="12" autocomplete="new-password"></div>
<div class="field"><label for="m032-conf">Confirmer le nouveau mot de passe</label><input id="m032-conf" type="password" name="mot_de_passe_confirmation" required minlength="12" autocomplete="new-password"></div>
<button class="primary" type="submit">Changer le mot de passe</button>
</form>
</section>
@endsection
