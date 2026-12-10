@extends('layouts.app')
@section('title', 'Rondes')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
@php $classeTaux = fn ($v) => $v === null ? '' : ($v < 70 ? 'x31-taux-bas' : ($v < 90 ? 'x31-taux-moyen' : 'x31-taux-bon')); @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Rondes</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.rondes.create') }}">Nouvelle ronde</a>@endif
            <a class="x28-bouton" href="{{ route('operations.garde.executions') }}">Historique des rondes</a> <a class="x28-bouton" href="{{ route('operations.garde.incidents') }}">Incidents</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="x28-panel">
        <h2>Taux de réalisation — {{ $mois }}</h2>
        <p class="x28-note">Une ronde est attendue par période complète de sa fréquence pendant la présence pointée des agents (vacations terminées du mois). Sont comptées les rondes <strong>complètes</strong> rattachées à ces vacations.</p>
        <form method="GET" action="{{ route('operations.garde.rondes') }}" class="x28-filtres">
            <label>Mois<input type="month" name="mois" value="{{ $mois }}"></label>
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ronde</th><th>Poste</th><th>Fréquence</th><th>Attendues</th><th>Complètes</th><th>Incomplètes</th><th>Anomalies</th><th>Taux</th></tr></thead>
            <tbody>
            @forelse($taux['lignes'] as $l)
                <tr><td>{{ $l['ronde'] }}@if(! $l['actif']) <small>(désactivée)</small>@endif</td><td>{{ $l['poste'] }}</td><td>{{ $l['frequence_min'] ? $l['frequence_min'].' min' : 'ponctuelle' }}</td>
                    <td>{{ $l['attendues'] }}</td><td>{{ $l['completes'] }}</td><td>{{ $l['incompletes'] }}</td><td>{{ $l['anomalies'] }}</td>
                    <td class="x31-taux {{ $classeTaux($l['taux']) }}">{{ $l['taux'] === null ? '—' : number_format($l['taux'], 1, ',', ' ').' %' }}</td></tr>
            @empty
                <tr><td colspan="8">Aucune ronde attendue ou réalisée ce mois-ci.</td></tr>
            @endforelse
            </tbody>
            @if(count($taux['lignes']) > 0)
            <tfoot><tr><th colspan="3">Total</th><th>{{ $taux['total']['attendues'] }}</th><th>{{ $taux['total']['completes'] }}</th><th>{{ $taux['total']['incompletes'] }}</th><th>{{ $taux['total']['anomalies'] }}</th>
                <th class="x31-taux {{ $classeTaux($taux['total']['taux']) }}">{{ $taux['total']['taux'] === null ? '—' : number_format($taux['total']['taux'], 1, ',', ' ').' %' }}</th></tr></tfoot>
            @endif
        </table></div>
    </section>

    <section class="x28-panel">
        <h2>Rondes définies</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ronde</th><th>Poste</th><th>Fréquence</th><th>Points</th><th>Dernière exécution</th><th>État</th><th>Actions</th></tr></thead>
            <tbody>
            @forelse($rondes as $r)
                <tr><td>{{ $r->nom }}</td><td>{{ $r->poste_nom }}<br><small>{{ $r->client_nom }}</small></td><td>{{ $r->frequence_min ? $r->frequence_min.' min' : 'ponctuelle' }}</td><td>{{ $r->nb_points }}</td>
                    <td>{{ $r->derniere_execution ? substr((string) $r->derniere_execution, 0, 16) : '—' }}</td><td>{{ $r->actif ? 'Active' : 'Désactivée' }}</td>
                    <td class="x28-actions">
                        @if($peutPlanifier && $r->actif)<a href="{{ route('operations.garde.rondes.saisie', $r->id) }}">Saisir une ronde</a>@endif
                        @if($peutGerer)<a href="{{ route('operations.garde.rondes.edit', $r->id) }}">Modifier</a>
                            <form method="POST" action="{{ route('operations.garde.rondes.bascule', $r->id) }}" class="x28-inline">@csrf<input type="hidden" name="actif" value="{{ $r->actif ? 0 : 1 }}"><button type="submit">{{ $r->actif ? 'Désactiver' : 'Réactiver' }}</button></form>@endif
                    </td></tr>
            @empty
                <tr><td colspan="7">Aucune ronde définie.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $rondes->links() }}
    </section>
</main>
@endsection
