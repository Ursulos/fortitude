@extends('layouts.app')
@section('title', 'Ronde réalisée')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>{{ $execution->ronde_nom }} — {{ substr((string) $execution->debut, 0, 16) }}</h1>
        <span class="x28-statut x31-{{ $execution->statut }}">{{ $execution->statut === 'complete' ? 'Complète' : 'Incomplète' }}</span></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    <section class="x28-panel">
        <dl class="x28-dl">
            <dt>Poste</dt><dd>{{ $execution->poste_nom }}</dd>
            <dt>Agent</dt><dd>{{ $execution->agent_nom ? $execution->agent_prenom.' '.$execution->agent_nom : '—' }}</dd>
            <dt>Plage</dt><dd>{{ substr((string) $execution->debut, 0, 16) }} → {{ substr((string) $execution->fin, 0, 16) }}</dd>
            <dt>Résultat</dt><dd>{{ $execution->nb_ok }} conforme(s), {{ $execution->nb_anomalies }} anomalie(s), {{ $execution->nb_non_visites }} non visité(s) sur {{ $execution->nb_points }} point(s)</dd>
            <dt>Observations</dt><dd>{{ $execution->observations ?? '—' }}</dd>
        </dl>
    </section>
    <section class="x28-panel">
        <h2>Contrôles</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Point</th><th>Résultat</th><th>Note</th><th>Heure</th></tr></thead>
            <tbody>
            @foreach($controles as $c)
                <tr><td>{{ $c->libelle }}@if($c->repere) <small>({{ $c->repere }})</small>@endif</td><td><span class="x28-statut x31-res-{{ $c->resultat }}">{{ $resultats[$c->resultat] }}</span></td>
                    <td>{{ $c->note ?? '—' }}</td><td>{{ $c->heure ? substr((string) $c->heure, 11, 5) : '—' }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @if($execution->nb_anomalies > 0 || count($incidents) > 0)
    <section class="x28-panel">
        <h2>Incidents liés</h2>
        @forelse($incidents as $i)<p><a href="{{ route('operations.garde.incidents.show', $i->id) }}">Incident n°{{ $i->id }}</a> — {{ $i->type }}, gravité {{ $i->gravite }} ({{ $i->statut }})</p>
        @empty<p>Aucun incident n’a été déclaré pour cette ronde.</p>@endforelse
        @if($peutPlanifier)<a class="x28-bouton" href="{{ route('operations.garde.incidents', ['execution' => $execution->id]) }}">Déclarer un incident</a>@endif
    </section>
    @endif
    <p><a href="{{ route('operations.garde.executions') }}">Retour à l’historique</a></p>
</main>
@endsection
