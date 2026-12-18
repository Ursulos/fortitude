@extends('layouts.app')
@section('title', 'Historique des alarmes')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Historique des alarmes</h1>
        <p class="x28-actions">@if($peutTraiter)<a class="x28-bouton" href="{{ route('operations.alarmes.create') }}">Enregistrer une alarme</a>@endif <a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a></p></div>
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.alarmes.historique') }}" class="x28-filtres">
            <label>Abonné<select name="abonne_id"><option value="">Tous</option>@foreach($abonnes as $a)<option value="{{ $a->id }}" @selected((int) ($filtres['abonne_id'] ?? 0) === (int) $a->id)>{{ $a->numero_abonne }} — {{ $a->client_nom }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Résultat<select name="resultat"><option value="">Tous</option>@foreach($resultats as $k => $l)<option value="{{ $k }}" @selected(($filtres['resultat'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Reçue</th><th>Type</th><th>Site</th><th>Prise en charge</th><th>État</th><th>Résultat</th></tr></thead>
            <tbody>
            @forelse($alarmes as $a)
                <tr>
                    <td><a href="{{ route('operations.alarmes.show', $a->id) }}">{{ $a->id }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($a->recu_le)->format('d/m/Y H:i:s') }}</td>
                    <td>{{ $types[$a->type] ?? $a->type }}@if($a->zone)<br><small>{{ $a->zone }}</small>@endif</td><td>{{ $a->client_nom }} — {{ $a->site_nom }}<br><small>{{ $a->numero_abonne }}</small></td>
                    <td>@if($a->prise_en_charge_le){{ \Illuminate\Support\Carbon::parse($a->prise_en_charge_le)->timestamp - \Illuminate\Support\Carbon::parse($a->recu_le)->timestamp }} s<br><small>{{ $a->operateur_nom }}</small>@else — @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$a->statut] }}</span></td><td>{{ $a->resultat ? $resultats[$a->resultat] : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7">Aucune alarme.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $alarmes->links() }}
    </section>
</main>
@endsection
