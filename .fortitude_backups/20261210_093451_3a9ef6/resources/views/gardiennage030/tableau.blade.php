@extends('layouts.app')
@section('title', 'Gardiennage')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete">
        <h1>Gardiennage — effectifs et présence</h1>
        <p class="x28-actions">
            <a class="x28-bouton" href="{{ route('operations.garde.planning') }}">Planning des vacations</a>
            <a class="x28-bouton" href="{{ route('operations.garde.agents') }}">Agents</a>
            <a class="x28-bouton" href="{{ route('operations.garde.postes') }}">Postes de garde</a>
            <a class="x28-bouton" href="{{ route('operations.garde.rapport') }}">Heures prestées</a>
        </p>
    </div>
    <section class="x28-panel">
        <div class="x28-kpis">
            <div><span>Agents en service</span><strong>{{ $i['en_service'] }}</strong></div>
            <div><span>Vacations aujourd’hui</span><strong>{{ $i['aujourdhui'] }}</strong></div>
            <div><span>À pourvoir (7 jours)</span><strong class="{{ $i['a_pourvoir_7j'] > 0 ? 'x30-note-alerte' : '' }}">{{ $i['a_pourvoir_7j'] }}</strong></div>
            <div><span>Non pointées</span><strong class="{{ $i['non_pointees'] > 0 ? 'x30-alerte' : '' }}">{{ $i['non_pointees'] }}</strong><small>agent affecté, pas arrivé après 15 min</small></div>
            <div><span>Habilitations à renouveler</span><strong class="{{ $i['habilitations_proches'] > 0 ? 'x30-note-alerte' : '' }}">{{ $i['habilitations_proches'] }}</strong><small>expirées ou sous 30 jours</small></div>
            <div><span>Heures prestées ce mois</span><strong>{{ number_format((float) $i['heures_mois'], 1, ',', ' ') }} h</strong></div>
        </div>
    </section>
    @if(count($habilitations) > 0)
    <section class="x28-panel">
        <h2>Habilitations à renouveler</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Agent</th><th>Matricule</th><th>Qualification</th><th>Expire le</th></tr></thead>
            <tbody>
            @foreach($habilitations as $a)
                <tr><td>{{ $a->prenom }} {{ $a->nom }}</td><td>{{ $a->matricule }}</td><td>{{ $a->qualification ?? '—' }}</td>
                    <td class="{{ $a->habilitation_jusqu_au < $aujourdhui ? 'x30-alerte' : 'x30-note-alerte' }}">{{ $a->habilitation_jusqu_au }}@if($a->habilitation_jusqu_au < $aujourdhui) (expirée : plus d’affectation possible)@endif</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @endif
    <p class="x28-note">Un agent dont l’habilitation expire avant la fin d’une vacation ne peut pas y être affecté. Les données des agents sont réservées aux membres de la société (jamais aux prestataires en mandat).</p>
</main>
@endsection
