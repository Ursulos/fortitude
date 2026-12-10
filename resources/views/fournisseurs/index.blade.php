@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div><h1>Fournisseurs</h1><p class="muted">Dettes et échéances calculées à partir des factures fournisseurs.</p></div>
    <div class="heading-actions">
        @can('create', \App\Models\FactureFournisseur::class)
            <a class="button-link primary" href="{{ route('fournisseurs.create') }}">Nouvelle facture fournisseur</a>
        @endcan
    </div>
</div>
<div class="finance-totals">
    <article><span>Montant TTC enregistré</span><strong>{{ \App\Support\Montant::afficher($totaux->ttc ?? '0') }}</strong></article>
    <article><span>Total payé cumulé</span><strong>{{ \App\Support\Montant::afficher($totaux->paye ?? '0') }}</strong></article>
    <article class="total-primary"><span>Reste à payer</span><strong>{{ \App\Support\Montant::afficher($totaux->reste ?? '0') }}</strong></article>
    <article><span>En retard</span><strong>{{ \App\Support\Montant::afficher($totaux->retard ?? '0') }}</strong></article>
    <article><span>Échéance proche</span><strong>{{ \App\Support\Montant::afficher($totaux->proche ?? '0') }}</strong></article>
</div>
<form class="finance-filters" method="get" action="{{ route('fournisseurs.index') }}">
    <div class="field"><label for="q">Référence ou fournisseur</label><input id="q" name="q" maxlength="120" value="{{ $q }}"></div>
    <div class="field"><label for="statut">Statut</label><select id="statut" name="statut"><option value="">Tous</option>
        @foreach(['en_retard'=>'En retard', 'echeance_proche'=>'Échéance proche', 'a_jour'=>'À jour', 'solde'=>'Soldé'] as $code => $libelle)
            <option value="{{ $code }}" @selected($statut === $code)>{{ $libelle }}</option>
        @endforeach
    </select></div>
    <div class="field"><label for="agence_id">Agence</label><select id="agence_id" name="agence_id"><option value="">Toutes les agences</option>
        @foreach($agences as $agence)<option value="{{ $agence->id }}" @selected($agenceId === (int) $agence->id)>{{ $agence->code }} — {{ $agence->nom }}</option>@endforeach
    </select></div>
    <button type="submit">Filtrer</button>
</form>
<div class="table-scroll"><table><thead><tr><th>Référence</th><th>Fournisseur</th><th>Date</th><th>Échéance</th><th class="money">TTC</th><th class="money">Payé</th><th class="money">Reste</th><th>Statut</th></tr></thead><tbody>
@forelse($factures as $facture)
    <tr><td><a href="{{ route('fournisseurs.show', $facture->id) }}">{{ $facture->reference }}</a></td>
        <td>{{ $facture->fournisseur }}</td><td>{{ $facture->date_facture }}</td><td>{{ $facture->echeance }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($facture->montant_ttc) }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($facture->montant_paye) }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($facture->reste_payer) }}</td>
        <td><span class="status status-{{ $facture->statut }}">{{ ['solde'=>'Soldé','en_retard'=>'En retard','echeance_proche'=>'Échéance proche','a_jour'=>'À jour'][$facture->statut] }}</span></td>
    </tr>
@empty<tr><td colspan="8">Aucune facture fournisseur pour ces critères.</td></tr>@endforelse
</tbody></table></div>
<div class="pagination-block">{{ $factures->links() }}</div>
<p class="muted">Les indicateurs concernent toutes les factures de la société active. Le total payé est cumulé, pas un total annuel.</p>
@endsection
