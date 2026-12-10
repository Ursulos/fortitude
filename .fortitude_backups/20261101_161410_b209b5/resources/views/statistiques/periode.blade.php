@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div>
        <h1>Statistiques par période</h1>
        <p class="muted">Encaissements, factures émises et avoirs — société active uniquement.</p>
    </div>
</div>
<form action="{{ route('statistiques.periode') }}" method="get" class="finance-filters">
    <div class="field">
        <label for="du">Du</label>
        <input id="du" name="du" type="date" required value="{{ $rapport['du'] }}">
        @error('du') <span class="field-error" role="alert">{{ $message }}</span> @enderror
    </div>
    <div class="field">
        <label for="au">Au</label>
        <input id="au" name="au" type="date" required value="{{ $rapport['au'] }}">
        @error('au') <span class="field-error" role="alert">{{ $message }}</span> @enderror
    </div>
    <button type="submit">Actualiser</button>
    <small class="muted">Dates inclusives. Maximum 60 semaines calendaires.</small>
</form>

<div class="finance-totals statistiques-totaux" aria-label="Synthèse de la période">
    <article class="total-primary">
        <span>Encaissements hors rejets</span>
        <strong class="money">{{ \App\Support\Montant::afficher($rapport['encaisse']['total']) }}</strong>
        <small>{{ $rapport['encaisse']['nombre'] }} paiement(s)</small>
    </article>
    <article>
        <span>Facturé TTC (hors reprises Sage)</span>
        <strong class="money">{{ \App\Support\Montant::afficher($rapport['facture']['total']) }}</strong>
        <small>{{ $rapport['facture']['nombre'] }} facture(s)</small>
    </article>
    <article>
        <span>Avoirs émis</span>
        <strong class="money">{{ \App\Support\Montant::afficher($rapport['avoir']['total']) }}</strong>
        <small>{{ $rapport['avoir']['nombre'] }} avoir(s)</small>
    </article>
    <article>
        <span>Encaissements rejetés (exclus)</span>
        <strong class="money">{{ \App\Support\Montant::afficher($rapport['rejete']['total']) }}</strong>
        <small>{{ $rapport['rejete']['nombre'] }} rejet(s)</small>
    </article>
</div>

<h2>Répartition des paiements par statut</h2>
<div class="table-scroll">
    <table>
        <thead><tr><th>Statut</th><th class="money">Nombre</th><th class="money">Montant</th></tr></thead>
        <tbody>
        @foreach ($rapport['statuts'] as $statut)
            <tr>
                <td><span class="status status-{{ $statut['code'] }}">{{ [
                    'credite' => 'Crédité',
                    'depose' => 'Déposé',
                    'recu_non_depose' => 'Reçu non déposé',
                    'rejete' => 'Rejeté',
                ][$statut['code']] ?? $statut['code'] }}</span></td>
                <td class="money">{{ $statut['nombre'] }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($statut['total']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
<p class="muted">Les montants rejetés figurent pour information, mais sont exclus des encaissements, des répartitions par mode/compte et des cumuls hebdomadaires.</p>

<div class="statistiques-repartitions">
    <section>
        <h2>Par mode de paiement</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Mode</th><th class="money">Nombre</th><th class="money">Montant</th></tr></thead>
                <tbody>
                @forelse($rapport['modes'] as $mode)
                    <tr><td>{{ $mode['libelle'] }}</td><td class="money">{{ $mode['nombre'] }}</td><td class="money">{{ \App\Support\Montant::afficher($mode['total']) }}</td></tr>
                @empty
                    <tr><td colspan="3">Aucun paiement pour cette période.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <section>
        <h2>Par compte de réception</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Compte</th><th class="money">Nombre</th><th class="money">Montant</th></tr></thead>
                <tbody>
                @forelse($rapport['comptes'] as $compte)
                    <tr><td>{{ $compte['libelle'] }}</td><td class="money">{{ $compte['nombre'] }}</td><td class="money">{{ \App\Support\Montant::afficher($compte['total']) }}</td></tr>
                @empty
                    <tr><td colspan="3">Aucun paiement pour cette période.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
</div>

<h2>Détail hebdomadaire</h2>
<p class="muted">Semaines ISO (lundi à dimanche), tronquées aux dates sélectionnées. Le cumul commence à zéro au début de la période.</p>
<div class="table-scroll statistiques-semaines">
    <table>
        <thead><tr><th>Semaine</th><th>Du</th><th>Au</th><th class="money">Nb. encaiss.</th><th class="money">Encaissé</th><th class="money">Facturé TTC</th><th class="money">Avoirs émis</th><th class="money">Cumul encaissé</th></tr></thead>
        <tbody>
        @foreach($rapport['semaines'] as $semaine)
            <tr>
                <td>{{ substr($semaine['cle'], 0, 4) }}-S{{ substr($semaine['cle'], 4, 2) }}</td>
                <td>{{ $semaine['debut'] }}</td><td>{{ $semaine['fin'] }}</td>
                <td class="money">{{ $semaine['nombre_encaisse'] }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($semaine['encaisse']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($semaine['facture']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($semaine['avoir']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($semaine['cumul_encaisse']) }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

<h2>Contrôle de cohérence</h2>
<div class="detail-panel statistiques-controle">
    @php
        $ecarts = $rapport['controle'];
        $coherent = $ecarts['ecart_encaisse'] === '0.00'
            && $ecarts['ecart_facture'] === '0.00'
            && $ecarts['ecart_avoir'] === '0.00'
            && $ecarts['ecart_nombre_encaisse'] === 0
            && $ecarts['ecart_nombre_facture'] === 0
            && $ecarts['ecart_nombre_avoir'] === 0;
    @endphp
    <p class="{{ $coherent ? 'statistiques-ok' : 'field-error' }}">
        {{ $coherent ? 'Totaux hebdomadaires cohérents avec les totaux de la période.' : 'Écart détecté : vérifier les données et les regroupements.' }}
    </p>
    <dl class="detail-list">
        <dt>Écart encaissé</dt><dd>{{ \App\Support\Montant::afficher($ecarts['ecart_encaisse']) }} ({{ $ecarts['ecart_nombre_encaisse'] }} écriture(s))</dd>
        <dt>Écart facturé</dt><dd>{{ \App\Support\Montant::afficher($ecarts['ecart_facture']) }} ({{ $ecarts['ecart_nombre_facture'] }} facture(s))</dd>
        <dt>Écart avoirs</dt><dd>{{ \App\Support\Montant::afficher($ecarts['ecart_avoir']) }} ({{ $ecarts['ecart_nombre_avoir'] }} avoir(s))</dd>
    </dl>
</div>
@endsection
