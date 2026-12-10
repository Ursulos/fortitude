@extends('layouts.app')
@section('title', 'Devis commerciaux')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
<main class="d25-page">
    <div class="d25-entete">
        <h1>Devis commerciaux</h1>
        @if($peutEcrire)<a class="d25-bouton" href="{{ route('commercial.devis.create') }}">Nouveau devis</a>@endif
    </div>
    <p class="d25-note">Cycle de vente : brouillon → envoyé → accepté (signature) → contrat. Les devis historiques de la V2 restent consultables dans le module Commercial.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="d25-kpis" aria-label="Indicateurs {{ $annee }}">
        <div><span>Devis émis {{ $annee }}</span><strong>{{ $synthese['envoyes'] }}</strong></div>
        <div><span>En cours</span><strong>{{ $synthese['en_cours'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['montant_en_cours']) }} HT</small></div>
        <div><span>À relancer</span><strong><a href="{{ route('commercial.devis.relances') }}">{{ $synthese['a_relancer'] }}</a></strong><small>@if($synthese['a_cloturer'] > 0)dont {{ $synthese['a_cloturer'] }} à clôturer (expirés depuis plus de 30 jours)@else voir la liste de relances @endif</small></div>
        <div><span>Acceptés</span><strong>{{ $synthese['acceptes'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['montant_signe']) }} HT</small></div>
        <div><span>Taux de transformation</span><strong>{{ $synthese['taux'] === null ? '—' : $synthese['taux'].' %' }}</strong><small>acceptés / (acceptés + refusés + expirés)</small></div>
        <div><span>Récurrent signé</span><strong>{{ \App\Support\Montant::afficher($synthese['recurrent_mensuel_signe']) }}</strong><small>par mois, HT</small></div>
        <div><span>Ponctuel à facturer</span><strong>{{ $synthese['a_facturer'] }}</strong><small>{{ \App\Support\Montant::afficher($synthese['a_facturer_ht']) }} HT</small></div>
    </section>

    <section class="d25-panel">
        <form method="GET" action="{{ route('commercial.devis.index') }}" class="d25-filtres">
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ request()->has('annee') ? request('annee') : $annee }}" placeholder="Toutes"></label>
            <label>Statut
                <select name="statut"><option value="">Tous</option>
                    @foreach($statuts as $s)<option value="{{ $s }}" @selected(($filtres['statut'] ?? '') === $s)>{{ \App\Models\DevisCommercial025::LIBELLES[$s] ?? ucfirst($s) }}</option>@endforeach
                </select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}" placeholder="Numéro ou objet"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Numéro</th><th>Date</th><th>Destinataire</th><th>Objet</th><th>Total HT</th><th>Validité</th><th>Statut</th></tr></thead>
            <tbody>
            @forelse($devis as $d)
                <tr>
                    <td><a href="{{ route('commercial.devis.show', $d->id) }}">{{ $d->numero }}</a>@if($d->revision > 1) <small>(rév. {{ $d->revision }})</small>@endif</td>
                    <td>{{ $d->date_devis }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td>
                    <td>{{ $d->objet }}</td>
                    <td>{{ \App\Support\Montant::afficher($d->total_ht) }}</td>
                    <td>{{ $d->date_validite }}</td>
                    <td><span class="d25-statut d25-statut-{{ $d->statutEffectif() }}">{{ \App\Models\DevisCommercial025::LIBELLES[$d->statutEffectif()] ?? $d->statutEffectif() }}</span></td>
                </tr>
            @empty
                <tr><td colspan="7">Aucun devis pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
