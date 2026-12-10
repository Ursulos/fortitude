@extends('layouts.app')
@section('content')
<p><a href="{{ route('fournisseurs.index') }}">Retour aux fournisseurs</a></p>
<div class="page-heading"><div><h1>{{ $factureFournisseur->reference }}</h1><p class="muted">{{ $factureFournisseur->fournisseur }}</p></div></div>
<div class="finance-totals">
    <article><span>TTC</span><strong>{{ \App\Support\Montant::afficher($calcul->montant_ttc) }}</strong></article>
    <article><span>Payé cumulé</span><strong>{{ \App\Support\Montant::afficher($calcul->montant_paye) }}</strong></article>
    <article class="total-primary"><span>Reste à payer</span><strong>{{ \App\Support\Montant::afficher($calcul->reste_payer) }}</strong></article>
</div>
<section class="detail-panel"><h2>Informations</h2><dl class="detail-list">
    <dt>Référence</dt><dd>{{ $calcul->reference }}</dd>
    <dt>Fournisseur</dt><dd>{{ $calcul->fournisseur }}</dd>
    <dt>Catégorie</dt><dd>{{ $calcul->categorie ?: 'Non renseignée' }}</dd>
    <dt>Agence</dt><dd>{{ $calcul->agence_nom ?: 'Non renseignée' }}</dd>
    <dt>Date facture</dt><dd>{{ $calcul->date_facture }}</dd>
    <dt>Échéance</dt><dd>{{ $calcul->echeance }}</dd>
    <dt>Statut</dt><dd><span class="status status-{{ $calcul->statut }}">{{ ['solde'=>'Soldé','en_retard'=>'En retard','echeance_proche'=>'Échéance proche','a_jour'=>'À jour'][$calcul->statut] }}</span></dd>
    <dt>Dernière date de paiement saisie</dt><dd>{{ $calcul->date_paiement ?: 'Aucun paiement' }}</dd>
    <dt>Observations</dt><dd class="pre-wrap">{{ $calcul->observations ?: 'Aucune' }}</dd>
</dl></section>
@can('payer', $factureFournisseur)
    @if($calcul->statut !== 'solde')
        <section class="detail-panel"><h2>Ajouter un paiement</h2>
            <p class="muted">Le montant ajouté augmente le total payé. Les versements individuels ne disposent pas encore d'un registre distinct dans le schéma.</p>
            <form method="post" action="{{ route('fournisseurs.payer', $factureFournisseur) }}" class="form-panel">
                @csrf
                <div class="field-grid">
                    <div class="field"><label for="date_paiement">Date de paiement *</label><input id="date_paiement" type="date" name="date_paiement" required value="{{ old('date_paiement', date('Y-m-d')) }}">@error('date_paiement')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="field"><label for="montant">Montant payé (Ar) *</label><input id="montant" name="montant" required inputmode="decimal" placeholder="50000.00" value="{{ old('montant') }}">@error('montant')<small class="field-error">{{ $message }}</small>@enderror</div>
                </div>
                <div class="form-actions"><button type="submit" class="primary">Enregistrer le versement</button></div>
            </form>
        </section>
    @endif
@endcan
@endsection
