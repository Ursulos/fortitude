@extends('layouts.app')
@section('title', 'Incidents')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Main courante — incidents</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.rondes') }}">Rondes</a> <a class="x28-bouton" href="{{ route('operations.garde.incidents.export', request()->except('page')) }}">Exporter (CSV)</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    <p class="x28-note">Décrivez les faits de façon factuelle. Ne saisissez ni donnée de santé, ni identité de tiers, ni mot de passe ou code d’accès.</p>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if($peutPlanifier)
    <section class="x28-panel">
        <details @if(request()->has('execution') || $errors->any()) open @endif><summary><strong>Déclarer un incident</strong></summary>
            <form method="POST" action="{{ route('operations.garde.incidents.store') }}" class="x28-bloc">@csrf
                @if(request()->integer('execution'))<input type="hidden" name="execution_id" value="{{ request()->integer('execution') }}">@endif
                <label>Poste<select name="poste_id" required><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) old('poste_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
                <label>Survenu le<input type="datetime-local" name="survenu_le" max="{{ $maintenant }}" value="{{ old('survenu_le', $maintenant) }}" required></label>
                <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Gravité<select name="gravite">@foreach($gravites as $k => $l)<option value="{{ $k }}" @selected(old('gravite', 'mineure') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Agent concerné (facultatif)<select name="agent_id"><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
                <label class="x28-large">Description des faits<textarea name="description" rows="4" minlength="5" maxlength="2000" required>{{ old('description') }}</textarea></label>
                <label class="x28-large">Mesures prises (facultatif)<textarea name="mesures_prises" rows="2" maxlength="2000">{{ old('mesures_prises') }}</textarea></label>
                <button type="submit">Enregistrer l’incident</button>
            </form>
        </details>
    </section>
    @endif

    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.incidents') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Gravité<select name="gravite"><option value="">Toutes</option>@foreach($gravites as $k => $l)<option value="{{ $k }}" @selected(($filtres['gravite'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Survenu le</th><th>Poste</th><th>Type</th><th>Gravité</th><th>État</th><th>Ticket</th></tr></thead>
            <tbody>
            @forelse($incidents as $i)
                <tr><td><a href="{{ route('operations.garde.incidents.show', $i->id) }}">{{ substr((string) $i->survenu_le, 0, 16) }}</a></td><td>{{ $i->poste_nom }}<br><small>{{ $i->client_nom }}</small></td><td>{{ $types[$i->type] }}</td>
                    <td><span class="x28-statut x31-grav-{{ $i->gravite }}">{{ $gravites[$i->gravite] }}</span></td><td>{{ $statuts[$i->statut] }}</td><td>{{ $i->ticket_reference ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="6">Aucun incident pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $incidents->links() }}
    </section>
</main>
@endsection
