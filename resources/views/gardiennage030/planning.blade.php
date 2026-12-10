@extends('layouts.app')
@section('title', 'Planning des vacations')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude029.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php
    $s = $planning['semaine'];
    $noms = ['Lun', 'Mar', 'Mer', 'Jeu', 'Ven', 'Sam', 'Dim'];
    $query = fn (string $d) => array_filter(['date' => $d, 'poste_id' => $filtres['poste_id'] ?? null, 'agent_id' => $filtres['agent_id'] ?? null]);
    $t = $planning['totaux'];
@endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Planning des vacations</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a> <a class="x28-bouton" href="{{ route('operations.garde.rapport') }}">Heures prestées</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="x28-panel">
        <div class="x28-nav-semaine">
            <a class="x28-bouton" href="{{ route('operations.garde.planning', $query($s['precedente'])) }}">← Semaine précédente</a>
            <strong>Du {{ \Carbon\Carbon::parse($s['debut'])->format('d/m/Y') }} au {{ \Carbon\Carbon::parse($s['fin'])->format('d/m/Y') }}</strong>
            <a class="x28-bouton" href="{{ route('operations.garde.planning', $query($s['suivante'])) }}">Semaine suivante →</a>
            <form method="GET" action="{{ route('operations.garde.planning') }}" class="x28-inline">
                <input type="hidden" name="date" value="{{ $s['debut'] }}">
                <select name="poste_id" aria-label="Poste"><option value="">Tous les postes</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select>
                <select name="agent_id" aria-label="Agent"><option value="">Tous les agents</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) ($filtres['agent_id'] ?? 0) === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select>
                <button type="submit">Filtrer</button>
            </form>
        </div>
        <p>{{ $t['vacations'] }} vacation(s)
            @if($t['a_pourvoir'] > 0) — <strong class="x30-note-alerte">{{ $t['a_pourvoir'] }} à pourvoir</strong>@endif
            @if($t['non_pointees'] > 0) — <strong class="x30-alerte">{{ $t['non_pointees'] }} non pointée(s)</strong>@endif
            @if($t['repos'] > 0) — <strong class="x30-note-alerte">{{ $t['repos'] }} avec repos de moins de 11 h</strong>@endif
            @if($t['absences'] > 0) — {{ $t['absences'] }} absence(s)@endif</p>
        @if(count($planning['surcharge']) > 0)
        <p class="x30-note-alerte">Plus de 48 h cette semaine : @foreach($planning['surcharge'] as $x){{ $x['nom'] }} ({{ number_format($x['heures'], 1, ',', ' ') }} h)@if(! $loop->last), @endif @endforeach</p>
        @endif
    </section>

    @if($peutPlanifier)
    <section class="x28-panel">
        <details><summary><strong>Créer une vacation</strong></summary>
            <form method="POST" action="{{ route('operations.garde.vacations.creer') }}" class="x28-bloc">@csrf
                <input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}">{{ $p->nom }}</option>@endforeach</select></label>
                <label>Jour<input type="date" name="jour" value="{{ $aujourdhui }}" required></label>
                <label>De<input type="time" name="heure_debut" value="18:00" required></label>
                <label>À (le lendemain si plus tôt)<input type="time" name="heure_fin" value="06:00" required></label>
                <label>Agent (facultatif)<select name="agent_id"><option value="">À pourvoir</option>@foreach($agents as $a)<option value="{{ $a->id }}">{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
                <button type="submit">Créer</button>
            </form>
        </details>
        <details><summary><strong>Générer des vacations en série</strong></summary>
            <form method="POST" action="{{ route('operations.garde.vacations.generer') }}" class="x28-bloc">@csrf
                <input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}">{{ $p->nom }}</option>@endforeach</select></label>
                <label>Du<input type="date" name="du" value="{{ $s['debut'] }}" required></label>
                <label>Au<input type="date" name="au" value="{{ $s['fin'] }}" required></label>
                <label>De<input type="time" name="heure_debut" value="18:00" required></label>
                <label>À<input type="time" name="heure_fin" value="06:00" required></label>
                <label>Agents par créneau<input type="number" name="nombre" min="1" max="20" value="1"></label>
                <fieldset><legend>Jours</legend>@foreach([1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'] as $n => $l)<label class="x28-case"><input type="checkbox" name="jours[]" value="{{ $n }}" @checked($n <= 5)> {{ $l }}</label>@endforeach</fieldset>
                <button type="submit">Générer</button>
            </form>
            <p class="x28-note">Les vacations créées sont « à pourvoir » ; l’opération peut être rejouée sans créer de doublons.</p>
        </details>
    </section>
    @endif

    @forelse($planning['postes'] as $poste)
    <section class="x28-panel">
        <h2>{{ $poste['nom'] }} <small>— {{ $poste['client'] }} · effectif requis {{ $poste['effectif_requis'] }}@if($poste['a_pourvoir'] > 0) · <span class="x30-note-alerte">{{ $poste['a_pourvoir'] }} à pourvoir</span>@endif</small></h2>
        <div class="x28-scroll"><table class="x28-planning">
            <thead><tr>@foreach($s['jours'] as $i => $j)<th>{{ $noms[$i] }} {{ \Carbon\Carbon::parse($j)->format('d/m') }}</th>@endforeach</tr></thead>
            <tbody><tr>
                @foreach($s['jours'] as $j)
                <td class="{{ $j === $aujourdhui ? 'x28-aujourdhui' : '' }}">
                    @foreach($poste['jours'][$j] as $c)
                    <div class="x30-carte x30-carte-{{ $c['statut'] }}">
                        <strong>{{ $c['heure_debut'] }}–{{ $c['heure_fin'] }}</strong> <small>{{ number_format($c['heures'], 1, ',', ' ') }} h · {{ $statuts[$c['statut']] }}</small>
                        @if($c['a_pourvoir'])<span class="x30-pourvoir">À POURVOIR</span>
                        @elseif($c['agent'])<span>{{ $c['agent'] }}</span>@endif
                        @if($c['arrivee_le'])<small>Arrivée {{ substr($c['arrivee_le'], 11, 5) }}@if($c['depart_le']) · départ {{ substr($c['depart_le'], 11, 5) }}@endif</small>@endif
                        @if($c['en_retard'])<small class="x30-alerte">Retard : {{ $c['retard_min'] }} min</small>@endif
                        @if($c['non_pointee'])<small class="x30-alerte">Non pointée</small>@endif
                        @if($c['repos_insuffisant'])<small class="x30-note-alerte">Repos de moins de 11 h</small>@endif
                        @if($c['observations'])<small>{{ $c['observations'] }}</small>@endif
                        @if($peutPlanifier && $c['statut'] === 'planifiee')
                        <details><summary>Actions</summary>
                            <form method="POST" action="{{ route('operations.garde.vacations.affecter', $c['id']) }}">@csrf
                                <input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <select name="agent_id" aria-label="Agent"><option value="">À pourvoir</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) $c['agent_id'] === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select>
                                <button type="submit">Affecter</button></form>
                            @if($c['agent_id'])
                            <form method="POST" action="{{ route('operations.garde.vacations.arrivee', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="datetime-local" name="instant" aria-label="Heure d’arrivée (maintenant si vide)"><button type="submit">Pointer l’arrivée</button></form>
                            <form method="POST" action="{{ route('operations.garde.vacations.absent', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="text" name="motif" placeholder="Motif de l’absence" minlength="3" maxlength="300" required aria-label="Motif de l’absence">
                                <select name="remplacant_id" aria-label="Remplaçant"><option value="">Sans remplaçant</option>@foreach($agents as $a)@if((int) $a->id !== (int) $c['agent_id'])<option value="{{ $a->id }}">{{ $a->prenom }} {{ $a->nom }}</option>@endif @endforeach</select>
                                <button type="submit">Déclarer l’absence</button></form>
                            @endif
                            <form method="POST" action="{{ route('operations.garde.vacations.annuler', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="text" name="motif" placeholder="Motif de l’annulation" minlength="3" maxlength="300" required aria-label="Motif de l’annulation"><button type="submit">Annuler la vacation</button></form>
                        </details>
                        @elseif($peutPlanifier && $c['statut'] === 'en_cours')
                        <details><summary>Actions</summary>
                            <form method="POST" action="{{ route('operations.garde.vacations.depart', $c['id']) }}">@csrf<input type="hidden" name="date" value="{{ $s['debut'] }}"><input type="hidden" name="poste_filtre" value="{{ $filtres['poste_id'] ?? '' }}">
                                <input type="datetime-local" name="instant" aria-label="Heure de départ (maintenant si vide)"><button type="submit">Pointer le départ</button></form>
                        </details>
                        @endif
                    </div>
                    @endforeach
                </td>
                @endforeach
            </tr></tbody>
        </table></div>
    </section>
    @empty
    <section class="x28-panel"><p>Aucune vacation cette semaine. @if($peutPlanifier) Créez-en une ou générez-en en série ci-dessus. @endif</p></section>
    @endforelse
</main>
@endsection
