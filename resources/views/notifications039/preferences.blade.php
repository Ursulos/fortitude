@extends('layouts.app')
@section('title', 'Préférences de notification')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Préférences de notification</h1><p class="x28-actions"><a class="x28-bouton" href="{{ route('notifications.index') }}">Notifications</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <p>La cloche en haut de l’écran est toujours active. Vous pouvez en plus recevoir un e-mail résumant les nouveautés (un seul message regroupé, jamais deux fois la même notification).</p>
        @unless($adresseUtilisable)<p class="x28-err">Votre adresse « {{ $email }} » n’est pas une adresse e-mail utilisable : aucun e-mail ne sera envoyé.</p>@endunless
        <form method="POST" action="{{ route('notifications.preferences.enregistrer') }}" class="x28-bloc">@csrf
            <label><input type="checkbox" name="email_actif" value="1" @checked(old('email_actif', $emailActif))> Recevoir les notifications par e-mail à {{ $email }}</label>
            <label>Niveau minimal<select name="niveau_email">@foreach($niveaux as $k => $l)<option value="{{ $k }}" @selected((int) old('niveau_email', $niveau) === $k)>{{ $l }}{{ $k === 3 ? ' seulement' : ($k === 2 ? ' et urgent' : ' (tout)') }}</option>@endforeach</select></label>
            <p><button type="submit" class="x28-bouton">Enregistrer</button></p>
        </form>
    </section>
</main>
@endsection
