@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021c.css') }}?v=1">
<header class="p021c-title">
    <div>
        <p class="p021c-eyebrow">FINANCE / RECOUVREMENT</p>
        <h1>Pilotage financier avancé</h1>
        <p>Une lecture rapide pour décider, les lignes détaillées sur demande.</p>
    </div>
    <a class="p021c-text-link" href="{{ route('recouvrement.index') }}">Ouvrir le recouvrement →</a>
</header>
<form method="get" action="{{ route('pilotage021c.index') }}" class="p021c-filter">
    <label for="p021c-annee">Millésime des factures
        <input type="number" min="2001" max="2100" id="p021c-annee" name="annee" value="{{ $annee }}" required>
    </label>
    <label for="p021c-agence">Agence
        <select id="p021c-agence" name="agence_id">
            <option value="">Toutes les agences</option>
            @foreach($listeAgences as $item)
                <option value="{{ $item->id }}" @selected($agence === (int)$item->id)>{{ $item->nom ?: $item->code }}</option>
            @endforeach
        </select>
    </label>
    <button type="submit">Actualiser</button>
    @if($agence !== null || $annee !== (int)now()->year)
        <a class="p021c-text-link" href="{{ route('pilotage021c.index') }}">Réinitialiser</a>
    @endif
</form>
@php
    $totFacture = \App\Support\Indicateurs021C::somme($rapport['agences'],'facturation_ttc');
    $totNet = \App\Support\Indicateurs021C::somme($rapport['agences'],'facturation_nette');
    $totRestant = \App\Support\Indicateurs021C::somme($rapport['agences'],'restant_cohorte');
    $totEchu = \App\Support\Indicateurs021C::somme($rapport['agences'],'impaye_echu');
    $taux = \App\Support\Indicateurs021C::tauxCouverture($totNet,$totRestant);
    $monnaie = fn ($v) => \App\Support\Montant::afficher((string) $v);
    $tranchesLibelles = ['0_7'=>'Aujourd’hui à J+7','8_15'=>'J+8 à J+15','16_30'=>'J+16 à J+30','plus_30'=>'Au-delà de J+30'];
@endphp
<div class="p021c-kpis">
    <article><span>Facturé TTC · {{ $annee }}</span><strong>{{ $monnaie($totFacture) }}</strong><small>Factures émises pendant le millésime</small></article>
    <article><span>Facturé net · {{ $annee }}</span><strong>{{ $monnaie($totNet) }}</strong><small>Après avoirs imputés et crédits alloués</small></article>
    <article><span>Couverture du portefeuille {{ $annee }}</span><strong>{{ $taux === null ? '—' : number_format($taux,1,',',' ').' %' }}</strong><small>Règlements et crédits constatés à ce jour ; pas un taux d'encaissement du mois</small></article>
    <article><span>Impayés échus · aujourd'hui</span><strong>{{ $monnaie($totEchu) }}</strong><small>Toutes années confondues, hors non-échu</small></article>
</div>
<p class="p021c-note">Deux lectures distinctes : les trois premiers indicateurs concernent les factures émises en {{ $annee }} ; les impayés et les échéances reflètent la situation actuelle, toutes années confondues. L'agence est celle du client à la date de consultation.</p>
<details class="p021c-section">
    <summary><span>Performance par agence</span><small>Facturation, couverture du portefeuille, risque actuel</small></summary>
    <div class="p021c-body">
        <div class="p021c-table-wrap"><table>
            <thead><tr><th>Agence</th><th class="number">Facturé TTC {{ $annee }}</th><th class="number">Part du facturé</th><th class="number">Net {{ $annee }}</th><th class="number">Couverture du portefeuille</th><th class="number">Impayés échus aujourd’hui</th><th class="number">+60 j</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($rapport['agences'] as $ligne)
                <tr>
                    <th scope="row">{{ $ligne->agence_nom ?: 'Sans agence' }}<small>{{ $ligne->agence_code ?: 'Non attribuée' }} · {{ $ligne->nombre_clients }} client(s)</small></th>
                    <td class="number">{{ $monnaie($ligne->facturation_ttc) }}</td>
                    <td class="number">{{ $agence !== null || (float)$totFacture <= 0 ? '—' : number_format(100 * (float)$ligne->facturation_ttc/(float)$totFacture,1,',',' ').' %' }}</td>
                    <td class="number">{{ $monnaie($ligne->facturation_nette) }}</td>
                    <td class="number">{{ $ligne->taux_couverture === null ? '—' : number_format($ligne->taux_couverture,1,',',' ').' %' }}</td>
                    <td class="number">{{ $monnaie($ligne->impaye_echu) }}</td>
                    <td class="number">{{ $monnaie($ligne->plus_60) }}</td>
                    <td>@if($ligne->agence_id)<a href="{{ route('recouvrement.index',['agence_id'=>$ligne->agence_id]) }}">Détails →</a>@else<span class="p021c-muted">Non attribuée</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="8">Aucun client pour les filtres sélectionnés.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <p class="p021c-note">La part du facturé n'est affichée que si toutes les agences sont sélectionnées. La couverture mesure la part nette des factures du millésime qui n'est plus due à ce jour, y compris par avoirs et crédits ; elle n'est pas le ratio des encaissements de la période. Les données sont ventilées selon l'agence actuelle du client.</p>
    </div>
</details>
<details class="p021c-section">
    <summary><span>Top 20 des clients débiteurs</span><small>Classement par montant restant dû, avec niveau de risque</small></summary>
    <div class="p021c-body">
        <div class="p021c-table-wrap"><table>
            <thead><tr><th>Client</th><th class="number">Total dû</th><th class="number">Échu</th><th class="number">Plus de 60 jours</th><th>Risque</th><th>Suivi</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($rapport['debiteurs'] as $client)
                <tr>
                    <th scope="row">{{ $client->nom }}<small>{{ $client->code }}</small></th>
                    <td class="number">{{ $monnaie($client->total_du) }}</td>
                    <td class="number">{{ $monnaie($client->impaye_echu) }}</td>
                    <td class="number">{{ $monnaie($client->tranche_plus_60) }}</td>
                    <td><span class="p021c-risk">{{ str_replace('_',' ',ucfirst($client->risque)) }}</span></td>
                    <td><small>Dernière action : {{ $client->derniere_action ? \Illuminate\Support\Carbon::parse($client->derniere_action)->format('d/m/Y') : '—' }}</small>
                    @if($client->prochaine_relance)<small>Relance : {{ \Illuminate\Support\Carbon::parse($client->prochaine_relance)->format('d/m/Y') }}</small>@endif</td>
                    <td><a href="{{ route('recouvrement.show',$client->client_id) }}">Dossier →</a></td>
                </tr>
            @empty
                <tr><td colspan="7">Aucun solde client à afficher.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>
</details>
<details class="p021c-section">
    <summary><span>Factures à échoir</span><small>Échéances à venir, regroupées par horizon</small></summary>
    <div class="p021c-body">
        <div class="p021c-buckets">
            @foreach($tranchesLibelles as $cle=>$libelle)
                @php($stat=$rapport['tranches']->get($cle))
                <article><span>{{ $libelle }}</span><strong>{{ $monnaie($stat->montant ?? 0) }}</strong><small>{{ $stat->nombre ?? 0 }} facture(s)</small></article>
            @endforeach
        </div>
        @if($rapport['sansEcheance'] > 0)
            <p class="p021c-warning">{{ $rapport['sansEcheance'] }} facture(s) avec un solde positif n'ont pas d'échéance calculable : vérifier les délais configurés.</p>
        @endif
        <div class="p021c-table-wrap"><table>
            <thead><tr><th>Échéance</th><th>Facture</th><th>Client</th><th class="number">Reste à payer</th><th>Action</th></tr></thead>
            <tbody>
                @forelse($rapport['factures'] as $facture)
                    <tr>
                        <td>{{ \Illuminate\Support\Carbon::parse($facture->echeance)->format('d/m/Y') }}</td>
                        <td>{{ $facture->numero }}</td>
                        <td>{{ $facture->client_nom }}</td>
                        <td class="number">{{ $monnaie($facture->reste_net) }}</td>
                        <td><a href="{{ route('recouvrement.show',$facture->client_id) }}">Dossier →</a></td>
                    </tr>
                @empty
                    <tr><td colspan="5">Aucune facture à échoir.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        <div class="p021c-pagination">{{ $rapport['factures']->links() }}</div>
        <p class="p021c-note">Échéances calculées avec les délais de paiement prévus dans la facture ou la société. Les créances déjà échues se trouvent dans « Recouvrement ».</p>
    </div>
</details>
<details class="p021c-section">
    <summary><span>Lire et interpréter ces indicateurs</span><small>Définitions, périmètre, limites</small></summary>
    <div class="p021c-body">
        <p>Le facturé TTC suit la date de facture et exclut les reprises Sage ; les soldes prennent en compte les règlements non rejetés, les avoirs et les crédits imputés.</p>
        <p>Le Top 20 classe les <strong>soldes dus totaux</strong> (échus + non échus). Le risque dépend uniquement du retard échu, avec les mêmes seuils que le module Recouvrement.</p>
        <p>Les tranches d'échéances mesurent les jours restants à compter d'aujourd'hui, sans se limiter à l'année filtrée. Le statut d'une facture peut évoluer au fil du temps.</p>
    </div>
</details>
@endsection
