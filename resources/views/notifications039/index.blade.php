@extends('layouts.app')
@section('title', 'Notifications')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $couleurs = [3 => 'x30-alerte', 2 => 'x30-note-alerte', 1 => '']; @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Notifications</h1>
        <p class="x28-actions"><form method="POST" action="{{ route('notifications.tout-lire') }}" class="x28-inline" style="display:inline">@csrf<button type="submit">Marquer les informations comme lues</button></form>
            <a class="x28-bouton" href="{{ route('notifications.preferences') }}">Préférences (e-mail)</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    <p class="x28-note">Les éléments « à traiter » restent affichés tant que la situation n’est pas réglée. Les informations disparaissent quand vous les marquez comme lues.</p>
    @forelse($elements as $e)
        <section class="x28-panel" style="margin-bottom:.6rem">
            <p><span class="x28-statut {{ $couleurs[$e['niveau']] }}">{{ $niveaux[$e['niveau']] }}</span> <strong>{{ $e['titre'] }}</strong>
                @if($e['actionnable'])<small>· à traiter</small>@endif</p>
            <p>{{ $e['message'] }}</p>
            <p><small>{{ $e['date'] !== '' ? \Illuminate\Support\Carbon::parse($e['date'])->locale('fr')->diffForHumans() : '' }}</small>
                <a class="x28-bouton" href="{{ $e['lien'] }}">Ouvrir</a>
                @unless($e['actionnable'])<form method="POST" action="{{ route('notifications.lire') }}" class="x28-inline" style="display:inline">@csrf<input type="hidden" name="cle" value="{{ $e['cle'] }}"><button type="submit">Marquer comme lu</button></form>@endunless</p>
        </section>
    @empty
        <section class="x28-panel"><p>Rien à signaler : tout est à jour.</p></section>
    @endforelse
</main>
@endsection
