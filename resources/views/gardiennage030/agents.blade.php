@extends('layouts.app')
@section('title', 'Agents de sécurité')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Agents de sécurité</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.agents.create') }}">Nouvel agent</a>@endif <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.agents') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Nom, prénom, matricule"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Matricule</th><th>Agent</th><th>Téléphone</th><th>Qualification</th><th>Habilitation</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($agents as $a)
                <tr>
                    <td>{{ $a->matricule }}</td><td>{{ $a->prenom }} {{ $a->nom }}</td><td>{{ $a->telephone ?? '—' }}</td><td>{{ $a->qualification ?? '—' }}</td>
                    <td class="{{ $a->habilitation_jusqu_au !== null && $a->habilitation_jusqu_au < $aujourdhui ? 'x30-alerte' : ($a->habilitation_jusqu_au !== null && $a->habilitation_jusqu_au <= $proche ? 'x30-note-alerte' : '') }}">{{ $a->habilitation_jusqu_au ?? '—' }}</td>
                    <td><span class="x28-statut x30-statut-{{ $a->statut }}">{{ $statuts[$a->statut] }}</span>@if($a->date_sortie) <small>({{ $a->date_sortie }})</small>@endif</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('operations.garde.agents.edit', $a->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('operations.garde.agents.statut', $a->id) }}" class="x28-inline">@csrf
                            <select name="statut" aria-label="Nouvel état">@foreach($statuts as $k => $l)@if($k !== $a->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select>
                            <button type="submit">Changer</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 7 : 6 }}">Aucun agent.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $agents->links() }}
    </section>
</main>
@endsection
