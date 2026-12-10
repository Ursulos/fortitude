@extends('layouts.app')
@section('title', 'Pipeline commercial du groupe')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Pipeline commercial du groupe</h1>
    <p class="d25-note">Devis commerciaux natifs de chaque société, pour l’année choisie. Chaque société vend à ses propres clients : ces chiffres ne contiennent aucune refacturation interne. Le taux de transformation est calculé sur les devis décidés (acceptés, refusés ou expirés).</p>
    <section class="d25-panel">
        <form method="GET" action="{{ route('pipeline025.index') }}" class="d25-filtres">
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ $annee }}" required></label>
            <button type="submit">Afficher</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Société</th><th>Émis</th><th>En cours</th><th>Montant en cours HT</th><th>Acceptés</th><th>Refusés</th><th>Expirés</th><th>Taux</th><th>Signé HT</th><th>Récurrent / mois</th><th>Ponctuel à facturer HT</th><th>À relancer</th></tr></thead>
            <tbody>
            @forelse($synthese['lignes'] as $l)
                <tr><td>{{ $l['nom'] }} ({{ $l['code'] }})</td><td>{{ $l['envoyes'] }}</td><td>{{ $l['en_cours'] }}</td><td>{{ $m($l['montant_en_cours']) }}</td>
                    <td>{{ $l['acceptes'] }}</td><td>{{ $l['refuses'] }}</td><td>{{ $l['expires'] }}</td>
                    <td>{{ $l['taux'] === null ? '—' : $l['taux'].' %' }}</td><td>{{ $m($l['montant_signe']) }}</td><td>{{ $m($l['recurrent_mensuel_signe']) }}</td><td>{{ $m($l['a_facturer_ht']) }}</td><td>{{ $l['a_relancer'] }}@if($l['a_cloturer'] > 0) <small>(+{{ $l['a_cloturer'] }} à clôturer)</small>@endif</td></tr>
            @empty
                <tr><td colspan="12">Aucune société.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th>Groupe</th><th>{{ $synthese['total']['envoyes'] }}</th><th>{{ $synthese['total']['en_cours'] }}</th><th>{{ $m($synthese['total']['montant_en_cours']) }}</th>
                <th>{{ $synthese['total']['acceptes'] }}</th><th>{{ $synthese['total']['refuses'] }}</th><th>{{ $synthese['total']['expires'] }}</th>
                <th>{{ $synthese['total']['taux'] === null ? '—' : $synthese['total']['taux'].' %' }}</th><th>{{ $m($synthese['total']['montant_signe']) }}</th><th>{{ $m($synthese['total']['recurrent_mensuel_signe']) }}</th><th>{{ $m($synthese['total']['a_facturer_ht']) }}</th><th>{{ $synthese['total']['a_relancer'] }}</th></tr></tfoot>
        </table></div>
    </section>
</main>
@endsection
