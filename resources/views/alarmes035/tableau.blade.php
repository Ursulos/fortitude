@extends('layouts.app')
@section('title', 'Télésurveillance')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php
    $duree = static function (int $s): string { $s = max(0, $s); return $s < 60 ? $s.' s' : ($s < 3600 ? intdiv($s, 60).' min '.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT).' s' : intdiv($s, 3600).' h '.str_pad((string) intdiv($s % 3600, 60), 2, '0', STR_PAD_LEFT).' min'); };
@endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Télésurveillance</h1>
        <p class="x28-actions">@if($peutTraiter)<a class="x28-bouton" href="{{ route('operations.alarmes.create') }}">Enregistrer une alarme</a>@endif
            <a class="x28-bouton" href="{{ route('operations.alarmes.historique') }}">Historique</a> <a class="x28-bouton" href="{{ route('operations.alarmes.abonnes') }}">Abonnés</a>
            <a class="x28-bouton" href="{{ route('operations.index') }}">Service et opérations</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <h2>En cours</h2>
        <div class="x28-kpis">
            <div><span>Alarmes ouvertes</span><strong class="{{ $t['ouvertes'] > 0 ? 'x30-note-alerte' : '' }}">{{ $t['ouvertes'] }}</strong></div>
            <div><span>Nouvelles, à prendre en charge</span><strong class="{{ $t['nouvelles'] > 0 ? 'x30-alerte' : '' }}">{{ $t['nouvelles'] }}</strong></div>
            <div><span>Hors délai de prise en charge</span><strong class="{{ $t['hors_delai'] > 0 ? 'x30-alerte' : '' }}">{{ $t['hors_delai'] }}</strong></div>
            <div><span>Reçues aujourd’hui</span><strong>{{ $t['aujourdhui'] }}</strong></div>
        </div>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Priorité</th><th>Type</th><th>Site</th><th>Reçue</th><th>Attente</th><th>État</th><th>Opérateur</th></tr></thead>
            <tbody>
            @forelse($file as $a)
                @php $attente = $a->statut === 'nouvelle' ? ($maintenant->timestamp - \Illuminate\Support\Carbon::parse($a->recu_le)->timestamp) : null; @endphp
                <tr>
                    <td><a href="{{ route('operations.alarmes.show', $a->id) }}">{{ $a->id }}</a></td>
                    <td class="{{ $a->priorite === 1 ? 'x30-alerte' : '' }}">{{ $a->priorite }}</td>
                    <td>{{ $types[$a->type] ?? $a->type }}@if($a->zone)<br><small>{{ $a->zone }}</small>@endif</td>
                    <td>{{ $a->client_nom }} — {{ $a->site_nom }}<br><small>{{ $a->numero_abonne }} · {{ $a->ville }}</small></td>
                    <td>{{ \Illuminate\Support\Carbon::parse($a->recu_le)->format('d/m H:i:s') }}</td>
                    <td class="{{ $attente !== null && $attente > $a->delai_cible_secondes ? 'x30-alerte' : '' }}">@if($attente !== null){{ $duree($attente) }} (cible {{ $duree((int) $a->delai_cible_secondes) }})@else — @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$a->statut] }}</span></td><td>{{ $a->operateur_nom ?? '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="8">Aucune alarme ouverte.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    <section class="x28-panel">
        <h2>30 derniers jours</h2>
        <div class="x28-kpis">
            <div><span>Alarmes reçues</span><strong>{{ $t['total_30j'] }}</strong></div>
            <div><span>Fausses alarmes</span><strong>{{ $t['fausses_30j'] }}</strong>@if($t['taux_fausses'] !== null)<small>{{ str_replace('.', ',', (string) $t['taux_fausses']) }} % des alarmes clôturées (hors tests)</small>@endif</div>
            <div><span>Délai moyen de prise en charge</span><strong>{{ $t['delai_moyen'] !== null ? $duree($t['delai_moyen']) : '—' }}</strong></div>
            <div><span>Prises en charge dans le délai cible</span><strong>{{ $t['respect_delai'] !== null ? str_replace('.', ',', (string) $t['respect_delai']).' %' : '—' }}</strong></div>
        </div>
        <h3>Sites générant le plus de fausses alarmes</h3>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Abonné</th><th>Site</th><th>Fausses alarmes</th><th>Suite à donner</th></tr></thead>
            <tbody>
            @forelse($t['sites_fausses'] as $s)
                <tr><td><a href="{{ route('operations.alarmes.abonnes.show', $s['abonne_id']) }}">{{ $s['numero_abonne'] }}</a></td><td>{{ $s['client'] }} — {{ $s['site'] }}</td><td>{{ $s['n'] }}</td>
                    <td>@if($s['a_traiter'])<span class="x30-note-alerte">Visite technique ou formation du client à prévoir</span>@else — @endif</td></tr>
            @empty
                <tr><td colspan="4">Aucune fausse alarme sur la période.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
