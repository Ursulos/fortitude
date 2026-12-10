@extends('layouts.app')
@section('title', 'Historique des rondes')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Historique des rondes</h1><a class="x28-bouton" href="{{ route('operations.garde.rondes') }}">Rondes</a></div>
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.executions') }}" class="x28-filtres">
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <label>Ronde<select name="ronde_id"><option value="">Toutes</option>@foreach($rondes as $r)<option value="{{ $r->id }}" @selected((int) ($filtres['ronde_id'] ?? 0) === (int) $r->id)>{{ $r->nom }}</option>@endforeach</select></label>
            <label>État<select name="statut"><option value="">Tous</option><option value="complete" @selected(($filtres['statut'] ?? '') === 'complete')>Complètes</option><option value="incomplete" @selected(($filtres['statut'] ?? '') === 'incomplete')>Incomplètes</option></select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <label class="x28-case"><input type="checkbox" name="anomalies" value="1" @checked(($filtres['anomalies'] ?? '') === '1')> Avec anomalie</label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Début</th><th>Ronde</th><th>Agent</th><th>État</th><th>Conformes</th><th>Anomalies</th><th>Non visités</th></tr></thead>
            <tbody>
            @forelse($executions as $e)
                <tr><td><a href="{{ route('operations.garde.executions.show', $e->id) }}">{{ substr((string) $e->debut, 0, 16) }}</a></td><td>{{ $e->ronde_nom }}<br><small>{{ $e->poste_nom }}</small></td>
                    <td>{{ $e->agent_nom ? $e->agent_prenom.' '.$e->agent_nom : '—' }}</td><td><span class="x28-statut x31-{{ $e->statut }}">{{ $e->statut === 'complete' ? 'Complète' : 'Incomplète' }}</span></td>
                    <td>{{ $e->nb_ok }}</td><td class="{{ $e->nb_anomalies > 0 ? 'x30-alerte' : '' }}">{{ $e->nb_anomalies }}</td><td>{{ $e->nb_non_visites }}</td></tr>
            @empty
                <tr><td colspan="7">Aucune ronde pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $executions->links() }}
    </section>
</main>
@endsection
