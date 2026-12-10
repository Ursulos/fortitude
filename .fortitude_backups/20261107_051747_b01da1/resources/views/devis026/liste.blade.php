@extends('layouts.app')
@section('title', 'Devis à facturer')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <h1>Devis à facturer</h1>
    <p class="d25-note">Devis acceptés comportant des lignes ponctuelles (installation, matériel, prestation unique). Les lignes récurrentes ne sont pas concernées : elles relèvent du contrat. Un devis ne donne lieu qu’à une facture.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-panel">
        <form method="GET" action="{{ route('factures.devis.index') }}" class="d25-filtres">
            <label>Afficher
                <select name="statut">
                    <option value="a_facturer" @selected($statut === 'a_facturer')>À facturer</option>
                    <option value="facture" @selected($statut === 'facture')>Déjà facturés</option>
                    <option value="" @selected($statut === null)>Tous</option>
                </select></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Devis</th><th>Accepté le</th><th>Destinataire</th><th>Objet</th><th>Ponctuel HT</th><th>TVA</th><th>Facture</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($devis as $d)
                <tr>
                    <td>{{ $d->numero }}</td><td>{{ $d->date_decision }}</td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td><td>{{ $d->objet }}</td>
                    <td>{{ $m($d->ponctuel_ht) }}</td><td>{{ $m($d->ponctuel_tva) }}</td>
                    <td>@if($d->facture_id)<a href="{{ route('factures.show', $d->facture_id) }}">{{ $d->facture_numero }}</a>@else À facturer @endif</td>
                    @if($peutEcrire)<td>@unless($d->facture_id)<a class="d25-bouton" href="{{ route('factures.devis.create', $d->id) }}">Facturer</a>@endunless</td>@endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 8 : 7 }}">Aucun devis dans cette liste.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
