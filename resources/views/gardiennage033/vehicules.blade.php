@extends('layouts.app')
@section('title', 'Véhicules')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Véhicules</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.vehicules.create') }}">Nouveau véhicule</a>@endif
            <a class="x28-bouton" href="{{ route('operations.garde.sorties') }}">Sorties</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.vehicules') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Immatriculation ou libellé"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Immatriculation</th><th>Véhicule</th><th>Type</th><th>Kilométrage</th><th>Échéances</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($vehicules as $v)
                <tr>
                    <td>{{ $v->immatriculation }}</td><td>{{ $v->libelle }}</td><td>{{ $types[$v->type] ?? $v->type }}</td>
                    <td>{{ number_format((int) $v->kilometrage, 0, ',', ' ') }} km</td>
                    <td>@forelse($alertes[$v->id] ?? [] as $a)<span class="{{ $a['niveau'] === 'expiree' ? 'x30-alerte' : 'x30-note-alerte' }}">{{ $a['libelle'] }} : {{ $a['detail'] }}</span><br>@empty — @endforelse</td>
                    <td><span class="x28-statut">{{ $statuts[$v->statut] }}</span>@if($v->en_mission) <strong>· en sortie</strong>@endif</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('operations.garde.vehicules.edit', $v->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('operations.garde.vehicules.statut', $v->id) }}" class="x28-inline">@csrf
                            <select name="statut" aria-label="Nouvel état">@foreach($statuts as $k => $l)@if($k !== $v->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select>
                            <button type="submit">Changer</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 7 : 6 }}">Aucun véhicule.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $vehicules->links() }}
    </section>
</main>
@endsection
