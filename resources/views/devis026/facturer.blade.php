@extends('layouts.app')
@section('title', 'Facturer le devis '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Facturer le devis {{ $devis->numero }}</h1>
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-panel">
        <dl class="d25-dl">
            <dt>Objet</dt><dd>{{ $devis->objet }}</dd>
            <dt>Destinataire</dt><dd>{{ $devis->client_nom ?? $devis->prospect_nom ?? '—' }}</dd>
            <dt>Accepté</dt><dd>le {{ $devis->date_decision }} par {{ $devis->signataire_client }}@if($devis->reference_bon_commande) — bon de commande {{ $devis->reference_bon_commande }}@endif</dd>
        </dl>
        <h2>Lignes ponctuelles à facturer</h2>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Désignation</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise</th><th>Total HT</th><th>TVA</th></tr></thead>
            <tbody>
            @foreach($ponctuel['lignes'] as $l)
                <tr><td>{{ $l['designation'] }}</td><td>{{ $l['quantite'] }}</td><td>{{ $m($l['prix_unitaire_ht']) }}</td><td>{{ $l['remise_pourcent'] }} %</td><td>{{ $m($l['total_ht']) }}</td><td>{{ $m($l['total_tva']) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot><tr><th colspan="4">Montant de la facture</th><th>{{ $m($ponctuel['ht']) }}</th><th>{{ $m($ponctuel['tva']) }}</th></tr></tfoot>
        </table></div>
        <p class="d25-note">Les lignes récurrentes ne sont pas facturées ici (contrat). La TVA de chaque tranche est répartie sur le cumul facturé : la somme des factures égale exactement le total du devis.</p>
        <p>Déjà facturé : <strong>{{ $m($situation['facture_ht']) }} HT</strong> — reste à facturer : <strong>{{ $m($situation['reste_ht']) }} HT</strong> (TVA {{ $m($situation['reste_tva']) }}).</p>
        @if(count($tranches) > 0)
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Nature</th><th>Facture</th><th>Date</th><th>HT</th><th>TVA</th></tr></thead>
            <tbody>@foreach($tranches as $t)<tr><td>{{ $t->rang }}</td><td>{{ ['acompte' => 'Acompte', 'intermediaire' => 'Intermédiaire', 'solde' => 'Solde'][$t->nature] }}</td><td><a href="{{ route('factures.show', $t->facture_id) }}">{{ $t->numero }}</a></td><td>{{ $t->date_facture }}</td><td>{{ $m($t->montant_ht) }}</td><td>{{ $m($t->montant_tva) }}</td></tr>@endforeach</tbody>
        </table></div>
        @endif
    </section>
    <form method="POST" action="{{ route('factures.devis.store', $devis->id) }}" class="d25-form">
        @csrf
        <section class="d25-panel">
            <h2>Que facturer ?</h2>
            @php $mode = old('mode', 'solde'); @endphp
            <label class="d25-case"><input type="radio" name="mode" value="solde" @checked($mode === 'solde')> Tout le reste ({{ $m($situation['reste_ht']) }} HT) — facture complète ou solde</label>
            <label class="d25-case"><input type="radio" name="mode" value="pourcentage" @checked($mode === 'pourcentage')> Un acompte en pourcentage du total ponctuel
                <input type="text" inputmode="decimal" name="pourcentage" value="{{ old('pourcentage') }}" size="6" placeholder="30" aria-label="Pourcentage de l’acompte"> %</label>
            <label class="d25-case"><input type="radio" name="mode" value="montant" @checked($mode === 'montant')> Un montant HT
                <input type="text" inputmode="decimal" name="montant" value="{{ old('montant') }}" size="12" placeholder="100000.00" aria-label="Montant HT de la tranche"></label>
        </section>
        <section class="d25-panel d25-grille">
            <label>Numéro de facture<input type="text" name="numero" maxlength="50" value="{{ old('numero') }}" required></label>
            <label>Date de facture<input type="date" name="date_facture" value="{{ old('date_facture', now()->toDateString()) }}" min="{{ $devis->date_decision }}" max="{{ now()->toDateString() }}" required></label>
            <label>Délai de paiement (jours)<input type="number" name="delai_jours" min="0" max="3650" value="{{ old('delai_jours', 30) }}"></label>
            @if($devis->client_id === null)
                <label>Client existant
                    <select name="client_id"><option value="">—</option>
                        @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) old('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                    </select></label>
                @if($peutCreerClient)
                    <label class="d25-case d25-large"><input type="checkbox" name="creer_client" value="1" @checked(old('creer_client'))> Ou créer le client à partir du prospect</label>
                    <label>Code du nouveau client<input type="text" name="client_code" maxlength="20" value="{{ old('client_code') }}"></label>
                    <label>Nom du client<input type="text" name="client_nom" maxlength="200" value="{{ old('client_nom', $prospect?->nom) }}"></label>
                @else
                    <p class="d25-note d25-large">Le devis n’a pas encore de client : choisissez un client existant, ou demandez à la direction de le créer.</p>
                @endif
            @endif
        </section>
        <p><button type="submit" class="d25-bouton">Créer la facture</button> <a href="{{ route('factures.devis.index') }}">Annuler</a></p>
    </form>
</main>
@endsection
