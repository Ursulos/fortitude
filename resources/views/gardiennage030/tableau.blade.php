@extends('layouts.app')
@section('title', 'Gardiennage')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
@php
    $p = $t['presence']; $r = $t['rondes']; $inc = $t['incidents'];
    $classeTaux = fn ($v) => $v === null ? '' : ($v < 70 ? 'x31-taux-bas' : ($v < 90 ? 'x31-taux-moyen' : 'x31-taux-bon'));
@endphp
<main class="x28-page">
    <div class="x28-entete">
        <h1>Gardiennage (Sentinel)</h1>
        <p class="x28-actions">
            <a class="x28-bouton" href="{{ route('operations.garde.planning') }}">Planning des vacations</a>
            <a class="x28-bouton" href="{{ route('operations.garde.rondes') }}">Rondes</a>
            <a class="x28-bouton" href="{{ route('operations.garde.incidents') }}">Incidents</a>
            <a class="x28-bouton" href="{{ route('operations.garde.agents') }}">Agents</a>
            <a class="x28-bouton" href="{{ route('operations.garde.postes') }}">Postes de garde</a>
            <a class="x28-bouton" href="{{ route('operations.garde.rapport') }}">Heures prestées</a>
            <a class="x28-bouton" href="{{ route('operations.garde.vehicules') }}">Véhicules</a>
            <a class="x28-bouton" href="{{ route('operations.garde.sorties') }}">Sorties</a>
        </p>
    </div>
    <section class="x28-panel">
        <h2>Présence</h2>
        <div class="x28-kpis">
            <div><span>Agents en service</span><strong>{{ $p['en_service'] }}</strong></div>
            <div><span>Vacations aujourd’hui</span><strong>{{ $p['aujourdhui'] }}</strong></div>
            <div><span>À pourvoir (7 jours)</span><strong class="{{ $p['a_pourvoir_7j'] > 0 ? 'x30-note-alerte' : '' }}">{{ $p['a_pourvoir_7j'] }}</strong></div>
            <div><span>Non pointées</span><strong class="{{ $p['non_pointees'] > 0 ? 'x30-alerte' : '' }}">{{ $p['non_pointees'] }}</strong><small>agent affecté, pas arrivé après 15 min</small></div>
            <div><span>Habilitations à renouveler</span><strong class="{{ $p['habilitations_proches'] > 0 ? 'x30-note-alerte' : '' }}">{{ $p['habilitations_proches'] }}</strong><small>expirées ou sous 30 jours</small></div>
            <div><span>Heures prestées ce mois</span><strong>{{ number_format((float) $p['heures_mois'], 1, ',', ' ') }} h</strong></div>
        </div>
    </section>
    <section class="x28-panel">
        <h2>Rondes — {{ $r['mois'] }}</h2>
        <div class="x28-kpis">
            <div><span>Taux de réalisation</span><strong class="x31-taux {{ $classeTaux($r['taux']) }}">{{ $r['taux'] === null ? '—' : number_format($r['taux'], 1, ',', ' ').' %' }}</strong><small>{{ $r['completes'] }} complète(s) sur {{ $r['attendues'] }} attendue(s)</small></div>
            <div><span>Rondes incomplètes</span><strong class="{{ $r['incompletes'] > 0 ? 'x30-note-alerte' : '' }}">{{ $r['incompletes'] }}</strong></div>
            <div><span>Anomalies relevées</span><strong class="{{ $r['anomalies'] > 0 ? 'x30-alerte' : '' }}">{{ $r['anomalies'] }}</strong><small><a href="{{ route('operations.garde.executions', ['anomalies' => 1]) }}">voir les rondes concernées</a></small></div>
        </div>
    </section>
    @php $f33 = app(\App\Services\VehiculesGarde033::class)->indicateurs(); @endphp
    <section class="x28-panel">
        <h2>Véhicules</h2>
        <div class="x28-kpis">
            <div><span>Véhicules (hors retirés)</span><strong>{{ $f33['total'] }}</strong></div>
            <div><span>En sortie</span><strong>{{ $f33['en_mission'] }}</strong></div>
            <div><span>En maintenance</span><strong class="{{ $f33['maintenance'] > 0 ? 'x30-note-alerte' : '' }}">{{ $f33['maintenance'] }}</strong></div>
            <div><span>Échéances à traiter</span><strong class="{{ $f33['alertes'] > 0 ? 'x30-alerte' : '' }}">{{ $f33['alertes'] }}</strong><small><a href="{{ route('operations.garde.vehicules') }}">assurance, visite technique, entretien</a></small></div>
            <div><span>Kilomètres ce mois</span><strong>{{ number_format($f33['km_mois'], 0, ',', ' ') }} km</strong></div>
        </div>
    </section>
    <section class="x28-panel">
        <h2>Incidents</h2>
        <div class="x28-kpis">
            <div><span>Ouverts</span><strong>{{ $inc['ouverts'] }}</strong></div>
            <div><span>Critiques ouverts</span><strong class="{{ $inc['critiques'] > 0 ? 'x30-alerte' : '' }}">{{ $inc['critiques'] }}</strong></div>
            <div><span>Majeurs ouverts</span><strong class="{{ $inc['majeurs'] > 0 ? 'x30-note-alerte' : '' }}">{{ $inc['majeurs'] }}</strong></div>
            <div><span>Mineurs ouverts</span><strong>{{ $inc['mineurs'] }}</strong></div>
            <div><span>Déclarés ce mois</span><strong>{{ $inc['du_mois'] }}</strong></div>
            <div><span>Délai moyen de clôture (90 j)</span><strong>{{ $inc['delai_cloture_h'] === null ? '—' : number_format($inc['delai_cloture_h'], 1, ',', ' ').' h' }}</strong></div>
        </div>
        @if(count($inc['critiques_ouverts']) > 0)
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Incident critique ouvert</th><th>Poste</th><th>Survenu le</th><th>État</th></tr></thead>
            <tbody>@foreach($inc['critiques_ouverts'] as $c)<tr><td><a href="{{ route('operations.garde.incidents.show', $c->id) }}">Incident n°{{ $c->id }}</a> — {{ $c->type }}</td><td>{{ $c->poste_nom }}</td><td>{{ substr((string) $c->survenu_le, 0, 16) }}</td><td>{{ $c->statut }}</td></tr>@endforeach</tbody>
        </table></div>
        @endif
        @if(count($inc['par_poste']) > 0)
        <h3>Postes les plus concernés (90 jours)</h3>
        <div class="x28-scroll"><table class="x28-table"><thead><tr><th>Poste</th><th>Incidents</th></tr></thead>
            <tbody>@foreach($inc['par_poste'] as $x)<tr><td>{{ $x['poste'] }}</td><td>{{ $x['incidents'] }}</td></tr>@endforeach</tbody></table></div>
        @endif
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
    <p class="x28-note">Un agent dont l’habilitation expire avant la fin d’une vacation ne peut pas y être affecté. Les données des agents et les incidents sont réservés aux membres de la société (jamais aux prestataires en mandat).</p>
</main>
@endsection
