@extends('layouts.app')
@section('title', 'Devis à facturer')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Devis à facturer</h1>
    <p class="d25-note">Devis acceptés comportant des lignes ponctuelles (installation, matériel, prestation unique). Ils se facturent en une fois ou par tranches (acompte, tranches, solde). Les lignes récurrentes ne sont pas concernées : elles relèvent du contrat.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-panel">
        <form method="GET" action="{{ route('factures.devis.index') }}" class="d25-filtres">
            <label>Afficher
                <select name="statut">
                    <option value="a_facturer" @selected($statut === 'a_facturer')>Reste à facturer</option>
                    <option value="partiel" @selected($statut === 'partiel')>Facturés en partie</option>
                    <option value="solde" @selected($statut === 'solde')>Entièrement facturés</option>
                    <option value="facture" @selected($statut === 'facture')>Au moins une facture</option>
                    <option value="" @selected($statut === null)>Tous</option>
                </select></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Devis</th><th>Accepté le</th><th>Destinataire</th><th>Objet</th><th>Ponctuel HT</th><th>Déjà facturé HT</th><th>Reste HT</th><th>Dernière facture</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($devis as $d)
                @php $reste = \Brick\Math\BigDecimal::of((string) $d->reste_ht); @endphp
                <tr>
                    <td>{{ $d->numero }}</td><td>{{ $d->date_decision }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td><td>{{ $d->objet }}</td>
                    <td>{{ $m($d->ponctuel_ht) }}</td><td>{{ $m($d->facture_ht) }}@if($d->nb_tranches > 0) <small>({{ $d->nb_tranches }})</small>@endif</td><td>{{ $m($reste->toScale(2)) }}</td>
                    <td>@if($d->facture_id)<a href="{{ route('factures.show', $d->facture_id) }}">{{ $d->facture_numero }}</a>@else À facturer @endif</td>
                    @if($peutEcrire)<td>@if($reste->isGreaterThan(0))<a class="d25-bouton" href="{{ route('factures.devis.create', $d->id) }}">{{ $d->nb_tranches > 0 ? 'Facturer la suite' : 'Facturer' }}</a>@endif</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 9 : 8 }}">Aucun devis dans cette liste.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
