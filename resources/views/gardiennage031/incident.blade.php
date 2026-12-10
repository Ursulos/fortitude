@extends('layouts.app')
@section('title', 'Incident')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Incident n°{{ $i->id }} — {{ $types[$i->type] }}</h1>
        <span class="x28-statut x31-grav-{{ $i->gravite }}">{{ $gravites[$i->gravite] }}</span></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <dl class="x28-dl">
            <dt>Poste</dt><dd>{{ $i->poste_nom }} — {{ $i->client_nom }}</dd>
            <dt>Survenu le</dt><dd>{{ substr((string) $i->survenu_le, 0, 16) }}</dd>
            <dt>Agent</dt><dd>{{ $i->agent_nom ? $i->agent_prenom.' '.$i->agent_nom : '—' }}</dd>
            <dt>État</dt><dd>{{ $statuts[$i->statut] }}@if($i->clos_le) (clos le {{ substr((string) $i->clos_le, 0, 16) }})@endif</dd>
            <dt>Ticket</dt><dd>@if($i->ticket_id)<a href="{{ route('operations.tickets.show', $i->ticket_id) }}">{{ $i->ticket_reference }}</a>@else Aucun @endif</dd>
            @if($i->execution_id)<dt>Ronde</dt><dd><a href="{{ route('operations.garde.executions.show', $i->execution_id) }}">Ronde n°{{ $i->execution_id }}</a></dd>@endif
        </dl>
        <h2>Description</h2>
        <p class="x31-historique">{{ $i->description }}</p>
        <h2>Mesures prises</h2>
        <p class="x31-historique">{{ $i->mesures_prises ?? 'Aucune mesure enregistrée.' }}</p>
    </section>
    @if($peutPlanifier)
    <section class="x28-panel">
        <h2>Suivi</h2>
        @if($i->statut !== 'clos')
        <form method="POST" action="{{ route('operations.garde.incidents.mesure', $i->id) }}" class="x28-bloc">@csrf
            <label>Ajouter une mesure<input type="text" name="mesure" minlength="3" maxlength="1000" required></label><button type="submit">Ajouter</button></form>
        @endif
        <form method="POST" action="{{ route('operations.garde.incidents.statut', $i->id) }}" class="x28-bloc">@csrf
            <label>Nouvel état<select name="statut">@foreach($statuts as $k => $l)@if($k !== $i->statut && ($k !== 'clos' || $peutClore) && ($i->statut !== 'clos' || $peutClore))<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select></label>
            <label>Mesure (obligatoire pour clore si aucune n’est enregistrée)<input type="text" name="mesure" maxlength="1000"></label>
            <button type="submit">Changer l’état</button></form>
        @if(! $peutClore && $i->gravite !== 'mineure')<p class="x28-note">Seule la direction clôt ou rouvre un incident majeur ou critique.</p>@endif
        @if($peutOuvrirTicket && $i->ticket_id === null && $i->statut !== 'clos')
        <form method="POST" action="{{ route('operations.garde.incidents.ticket', $i->id) }}">@csrf<button type="submit">Ouvrir un ticket d’intervention</button></form>
        @endif
    </section>
    @endif
    <p><a href="{{ route('operations.garde.incidents') }}">Retour à la main courante</a></p>
</main>
@endsection
