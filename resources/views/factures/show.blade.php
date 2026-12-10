@extends('layouts.app')
@section('content')
<p><a href="{{ route('factures.index') }}">Retour aux factures</a></p>
<div class="page-heading"><div><h1>Facture {{ $facture->numero }}</h1><p class="muted">{{ $client->code }} — {{ $client->nom }}</p></div>
<div class="heading-actions">@can('create', \App\Models\Encaissement::class)<a class="button-link" href="{{ route('encaissements.create', ['numero' => $facture->numero]) }}">Enregistrer un paiement</a>@endcan
@can('create', \App\Models\Avoir::class)<a class="button-link" href="{{ route('avoirs.create') }}">Nouvel avoir</a>@endcan</div></div>
<div class="finance-totals">
    <article><span>TTC</span><strong>{{ \App\Support\Montant::afficher($calcul->ttc) }}</strong></article>
    <article><span>Encaissement hors rejet</span><strong>{{ \App\Support\Montant::afficher($calcul->encaisse) }}</strong></article>
    <article><span>Avoir sur facture</span><strong>{{ \App\Support\Montant::afficher($calcul->avoirs_facture) }}</strong></article>
    <article><span>Crédit imputé</span><strong>{{ \App\Support\Montant::afficher($calcul->credit_global_impute) }}</strong></article>
    <article class="total-primary"><span>Reste net</span><strong>{{ \App\Support\Montant::afficher($calcul->reste_net) }}</strong></article>
</div>
<section class="detail-panel"><h2>Détails</h2><dl class="detail-list">
    <dt>Date</dt><dd>{{ $facture->date_facture }}</dd><dt>Échéance</dt><dd>{{ $calcul->echeance }}</dd>
    <dt>Statut</dt><dd><span class="status status-{{ $calcul->statut }}">{{ \App\Support\StatutComptable::facture($calcul->statut) }}</span></dd>
    <dt>Origine</dt><dd>{{ $facture->origine === 'reprise_solde' ? 'Reprise de solde' : 'Facture émise' }}</dd>
    <dt>Montant HT</dt><dd>{{ \App\Support\Montant::afficher($facture->montant_ht) }}</dd>
    <dt>TVA</dt><dd>{{ \App\Support\Montant::afficher($facture->tva) }}</dd>
    <dt>Service</dt><dd>{{ $facture->type_service ?: 'Non renseigné' }}</dd>
    <dt>Observations</dt><dd class="pre-wrap">{{ $facture->observations ?: 'Aucune' }}</dd>
</dl></section>
<h2>Encaissements associés</h2>
<div class="table-scroll"><table><thead><tr><th>Date</th><th>Référence</th><th>Statut</th><th class="money">Montant</th></tr></thead><tbody>
@forelse($encaissements as $paiement)<tr><td>{{ $paiement->date_encaissement }}</td><td>{{ $paiement->reference }}</td>
<td>{{ \App\Support\StatutComptable::encaissement($paiement->statut) }}</td><td class="money">{{ \App\Support\Montant::afficher($paiement->montant) }}</td></tr>
@empty<tr><td colspan="4">Aucun encaissement lié.</td></tr>@endforelse
</tbody></table></div>
<h2>Avoirs liés à la facture</h2>
<div class="table-scroll"><table><thead><tr><th>Numéro</th><th>Date</th><th>Motif</th><th class="money">Montant</th></tr></thead><tbody>
@forelse($avoirs as $avoir)<tr><td>{{ $avoir->numero }}</td><td>{{ $avoir->date_avoir }}</td><td>{{ $avoir->motif }}</td><td class="money">{{ \App\Support\Montant::afficher($avoir->montant) }}</td></tr>
@empty<tr><td colspan="4">Aucun avoir sur cette facture.</td></tr>@endforelse
</tbody></table></div>
@endsection
