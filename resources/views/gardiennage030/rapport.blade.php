@extends('layouts.app')
@section('title', 'Heures prestées')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $h = fn ($v) => number_format((float) $v, 2, ',', ' '); $csv = array_filter(['mois' => $r['mois'], 'poste_id' => $filtres['poste_id'] ?? null, 'format' => 'csv']); @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Heures prestées — {{ $r['mois'] }}</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.rapport', $csv) }}">Exporter en CSV</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    <p class="x28-note">Heures prévues d’après le planning ; heures prestées d’après les pointages d’arrivée et de départ des vacations terminées. Un retard est compté au-delà de 15 minutes de tolérance.</p>
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.rapport') }}" class="x28-filtres">
            <label>Mois<input type="month" name="mois" value="{{ $r['mois'] }}"></label>
            <label>Poste<select name="poste_id"><option value="">Tous</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) ($filtres['poste_id'] ?? 0) === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Poste</th><th>Agent</th><th>Vacations</th><th>Heures prévues</th><th>Heures prestées</th><th>Absences</th><th>Retards</th><th>Minutes de retard</th></tr></thead>
            <tbody>
            @forelse($r['lignes'] as $l)
                <tr><td>{{ $l['poste'] }}<br><small>{{ $l['client'] }}</small></td><td>{{ $l['agent'] }}@if($l['matricule']) <small>({{ $l['matricule'] }})</small>@endif</td>
                    <td>{{ $l['vacations'] }}</td><td>{{ $h($l['prevues_h']) }}</td><td>{{ $h($l['prestees_h']) }}</td><td>{{ $l['absences'] }}</td><td>{{ $l['retards'] }}</td><td>{{ $l['retard_min'] }}</td></tr>
            @empty
                <tr><td colspan="8">Aucune vacation ce mois-ci.</td></tr>
            @endforelse
            </tbody>
            @if(count($r['lignes']) > 0)
            <tfoot><tr><th colspan="2">Total</th><th>{{ $r['total']['vacations'] }}</th><th>{{ $h($r['total']['prevues_h']) }}</th><th>{{ $h($r['total']['prestees_h']) }}</th><th>{{ $r['total']['absences'] }}</th><th>{{ $r['total']['retards'] }}</th><th>{{ $r['total']['retard_min'] }}</th></tr></tfoot>
            @endif
        </table></div>
    </section>
</main>
@endsection
