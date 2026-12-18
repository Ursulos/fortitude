@extends('layouts.app')
@section('title', 'Abonnés de la télésurveillance')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Abonnés de la télésurveillance</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.alarmes.abonnes.create') }}">Nouvel abonné</a>@endif <a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.alarmes.abonnes') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="N° abonné, client, site, ville"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N° abonné</th><th>Client et site</th><th>Ville</th><th>Mot de passe verbal</th><th>État</th></tr></thead>
            <tbody>
            @forelse($abonnes as $a)
                <tr><td><a href="{{ route('operations.alarmes.abonnes.show', $a->id) }}">{{ $a->numero_abonne }}</a></td><td>{{ $a->client_nom }} — {{ $a->site_nom }}</td><td>{{ $a->ville }}</td>
                    <td class="{{ $a->mot_de_passe_defini ? '' : 'x30-note-alerte' }}">{{ $a->mot_de_passe_defini ? 'Défini' : 'À définir' }}</td>
                    <td><span class="x28-statut">{{ $statuts[$a->statut] }}</span>@if($a->alarme_ouverte) <strong class="x30-alerte">· alarme ouverte</strong>@endif</td></tr>
            @empty
                <tr><td colspan="5">Aucun abonné.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $abonnes->links() }}
    </section>
</main>
@endsection
