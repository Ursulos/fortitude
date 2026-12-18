@extends('layouts.app')
@section('title', 'Dossiers du personnel')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Dossiers du personnel</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('rh.salaries.create') }}">Nouveau dossier</a>@endif
            <a class="x28-bouton" href="{{ route('rh.conges') }}">Congés</a> <a class="x28-bouton" href="{{ route('rh.index') }}">Ressources humaines</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('rh.salaries') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Contrat<select name="type_contrat"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type_contrat'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Nom, prénom, matricule, fonction"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Matricule</th><th>Salarié</th><th>Fonction</th><th>Contrat</th><th>Entrée</th><th>Fin de contrat</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($salaries as $s)
                <tr>
                    <td>{{ $s->matricule }}</td><td>{{ $s->prenom }} {{ $s->nom }}<br><small>{{ $s->telephone ?? '' }} {{ $s->email ?? '' }}</small></td><td>{{ $s->fonction }}</td>
                    <td>{{ $types[$s->type_contrat] ?? $s->type_contrat }}</td><td>{{ \Illuminate\Support\Carbon::parse($s->date_entree)->format('d/m/Y') }}</td>
                    <td class="{{ $s->date_fin_contrat !== null && $s->statut !== 'sorti' && (string) $s->date_fin_contrat < $aujourdhui ? 'x30-alerte' : ($s->date_fin_contrat !== null && $s->statut !== 'sorti' && (string) $s->date_fin_contrat <= $proche ? 'x30-note-alerte' : '') }}">{{ $s->date_fin_contrat ? \Illuminate\Support\Carbon::parse($s->date_fin_contrat)->format('d/m/Y') : '—' }}</td>
                    <td><span class="x28-statut">{{ $statuts[$s->statut] }}</span>@if($s->date_sortie) <small>({{ \Illuminate\Support\Carbon::parse($s->date_sortie)->format('d/m/Y') }})</small>@endif</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('rh.salaries.edit', $s->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('rh.salaries.statut', $s->id) }}" class="x28-inline">@csrf
                            <select name="statut" aria-label="Nouvel état">@foreach($statuts as $k => $l)@if($k !== $s->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select>
                            <button type="submit">Changer</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 8 : 7 }}">Aucun dossier.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $salaries->links() }}
    </section>
</main>
@endsection
