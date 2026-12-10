@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div><h1>Factures</h1><p class="muted">Montants calculés depuis la vue financière MySQL.</p></div>
    <div class="heading-actions">
        @can('create', \App\Models\Facture::class)<a class="button-link primary" href="{{ route('factures.create') }}">Nouvelle facture</a>@endcan
    </div>
</div>
<form class="finance-filters" method="get" action="{{ route('factures.index') }}">
    <div class="field"><label for="annee">Année</label><input id="annee" type="number" min="2000" max="2100" name="annee" value="{{ $annee }}"></div>
    <div class="field"><label for="q">Numéro ou client</label><input id="q" name="q" value="{{ $q }}" maxlength="100"></div>
    <div class="field"><label for="statut">Statut</label><select id="statut" name="statut">
        <option value="">Tous</option>
        @foreach(['en_retard','en_cours','a_echoir','soldee','credit_client','a_verifier'] as $valeur)
            <option value="{{ $valeur }}" @selected($statut === $valeur)>{{ \App\Support\StatutComptable::facture($valeur) }}</option>
        @endforeach
    </select></div>
    <button type="submit">Filtrer</button>
</form>
<div class="table-scroll"><table><thead><tr><th>Numéro</th><th>Date</th><th>Client</th><th class="money">TTC</th><th class="money">Encaissé</th><th class="money">Reste net</th><th>Échéance</th><th>Statut</th></tr></thead>
<tbody>@forelse($factures as $facture)
    <tr><td><a href="{{ route('factures.show', $facture->id) }}">{{ $facture->numero }}</a></td>
        <td>{{ $facture->date_facture }}</td><td>{{ $facture->client_nom }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($facture->ttc) }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($facture->encaisse) }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($facture->reste_net) }}</td>
        <td>{{ $facture->echeance }}</td><td><span class="status status-{{ $facture->statut }}">{{ \App\Support\StatutComptable::facture($facture->statut) }}</span></td></tr>
@empty<tr><td colspan="8">Aucune facture pour ces critères.</td></tr>@endforelse
</tbody></table></div>
<div class="pagination-block">{{ $factures->links() }}</div>
@endsection
