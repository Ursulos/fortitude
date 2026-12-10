@extends('layouts.app')
@section('content')
<div class="page-heading">
    <div>
        <h1>Vue Holding</h1>
        <p class="muted">Consolidation en temps réel des sociétés enregistrées dans Fortitude Partners.</p>
    </div>
</div>
<form method="get" action="{{ route('holding.index') }}" class="finance-filters">
    <div class="field">
        <label for="annee">Année d'analyse</label>
        <input id="annee" name="annee" type="number" min="2001" max="2100" value="{{ $annee }}" required>
        @error('annee') <span role="alert" class="field-error">{{ $message }}</span> @enderror
    </div>
    <button type="submit">Actualiser</button>
    <span class="muted">Comparaison avec {{ $annee - 1 }} — situation des créances et dettes au {{ $rapport['date_situation'] }}.</span>
</form>

<p class="holding-coverage" role="status">{{ $rapport['nombre_societes'] }} société(s) enregistrée(s), dont {{ $rapport['nombre_actives'] }} active(s). Les sociétés non enregistrées ne sont pas incluses dans les totaux. Les sociétés inactives enregistrées restent comptabilisées.</p>

@php($n = $rapport['total']['annuel'][$annee])
@php($n1 = $rapport['total']['annuel'][$annee - 1])
@php($s = $rapport['total']['situation'])
<div class="finance-totals holding-totals">
    <article class="total-primary">
        <span>Facturé TTC {{ $annee }} — hors reprises Sage</span>
        <strong>{{ \App\Support\Montant::afficher($n['facture_ttc']) }}</strong>
        <small>{{ $n['nombre_factures'] }} facture(s) · {{ $annee - 1 }} : {{ \App\Support\Montant::afficher($n1['facture_ttc']) }}</small>
    </article>
    <article>
        <span>Facturé net {{ $annee }}</span>
        <strong>{{ \App\Support\Montant::afficher($n['facture_net']) }}</strong>
        <small>Avoirs imputés : {{ \App\Support\Montant::afficher($n['avoirs_imputes']) }}</small>
    </article>
    <article>
        <span>Encaissé {{ $annee }} — hors rejets</span>
        <strong>{{ \App\Support\Montant::afficher($n['encaisse']) }}</strong>
        <small>{{ $annee - 1 }} : {{ \App\Support\Montant::afficher($n1['encaisse']) }}</small>
    </article>
    <article>
        <span>Total dû clients — situation actuelle</span>
        <strong>{{ \App\Support\Montant::afficher($s['total_du']) }}</strong>
        <small>Échu {{ \App\Support\Montant::afficher($s['impaye_echu']) }} · non échu {{ \App\Support\Montant::afficher($s['non_echu']) }}</small>
    </article>
</div>



@php
    $mensuelHolding020j = array_map(static fn ($m) => [
        'label' => sprintf('%02d', $m['mois']),
        'values' => [$m['facture_n'], $m['facture_n1']],
    ], $rapport['mensuel']);
    $societesHolding020j = array_map(static fn ($societe) => [
        'label' => (string) $societe['nom'],
        'values' => [$societe['annuel'][$annee]['facture_ttc']],
    ], $rapport['societes']);
    $retardsHolding020j = [
        ['label' => '0–30 j', 'values' => [$s['tranche_0_30']]],
        ['label' => '31–60 j', 'values' => [$s['tranche_31_60']]],
        ['label' => '+60 j', 'values' => [$s['tranche_plus_60']]],
    ];
@endphp
<section class="ft-chart-card-020j ft-chart-primary-020j" aria-labelledby="titre-holding-020j">
    <div class="ft-chart-head-020j">
        <div><h2 id="titre-holding-020j">Évolution du facturé groupe</h2><p>12 mois · Facturé TTC hors reprises Sage · {{ $annee }} vs {{ $annee - 1 }}</p></div>
        <span class="ft-chart-unit-020j">MGA</span>
    </div>
    <div class="ft-chart-020j" data-ft-chart-type="line" data-ft-chart-title="Évolution du facturé TTC du groupe"
         data-ft-chart-labels="{{ json_encode([(string) $annee, (string) ($annee - 1)], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
         data-ft-chart-series="{{ json_encode($mensuelHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
        <p>Graphique indisponible sans JavaScript : voir la rubrique « Évolution mensuelle comparée » ci-dessous.</p>
    </div>
</section>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Contribution des sociétés au facturé TTC</span><small>Comparaison {{ $annee }}</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Sociétés enregistrées uniquement, y compris sociétés inactives. Les montants exacts figurent dans « Synthèse par société ».</p>
        <div class="ft-chart-020j" data-ft-chart-type="bar" data-ft-chart-title="Facturé TTC par société"
             data-ft-chart-labels="{{ json_encode(['Facturé TTC'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($societesHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Ouvrir « Synthèse par société » pour consulter les montants détaillés.</p>
        </div>
    </div>
</details>
<details class="ft-accordion-020h ft-chart-fold-020j">
    <summary class="ft-accordion-summary-020h"><span>Ancienneté des créances échues</span><small>Situation actuelle</small></summary>
    <div class="ft-accordion-body-020h">
        <p class="ft-chart-intro-020j">Balance âgée à la date de consultation, et non historique de l'année filtrée.</p>
        <div class="ft-chart-020j" data-ft-chart-type="bar" data-ft-chart-title="Créances échues par ancienneté"
             data-ft-chart-labels="{{ json_encode(['Créances échues'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}"
             data-ft-chart-series="{{ json_encode($retardsHolding020j, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) }}">
            <p>Ouvrir « Créances, trésorerie et fournisseurs » pour les montants exacts.</p>
        </div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Synthèse par société — comparaison des résultats</span><small>Détail des sociétés</small></summary>
    <div class="ft-accordion-body-020h">
<div class="table-scroll holding-table">
    <table>
        <thead><tr><th>Société</th><th>Statut</th><th class="money">Facturé TTC {{ $annee }}</th><th class="money">Facturé net</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Échu actuel</th><th class="money">Total dû actuel</th><th class="money">Dette fournisseurs</th></tr></thead>
        <tbody>
        @forelse($rapport['societes'] as $societe)
            <tr>
                <td><strong>{{ $societe['nom'] }}</strong><br><small class="muted">{{ $societe['code'] }}</small></td>
                <td><span class="status {{ $societe['actif'] ? 'status-soldee' : 'status-rejete' }}">{{ $societe['actif'] ? 'Active' : 'Inactive' }}</span></td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['facture_ttc']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['facture_net']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['annuel'][$annee]['encaisse']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['impaye_echu']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['total_du']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($societe['situation']['fournisseurs_restant']) }}</td>
            </tr>
        @empty
            <tr><td colspan="8">Aucune société enregistrée. La consolidation ne contient pas de données.</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr><th colspan="2">Total groupe</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['facture_ttc']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['facture_net']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($n['encaisse']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['impaye_echu']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['total_du']) }}</th>
                <th class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_restant']) }}</th>
            </tr>
        </tfoot>
    </table>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Créances, trésorerie et fournisseurs</span><small>Situation actuelle</small></summary>
    <div class="ft-accordion-body-020h">
<div class="holding-sections">
    <section>
        <h2>Balance âgée — situation actuelle</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>0 à 30 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_0_30']) }}</dd>
                <dt>31 à 60 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_31_60']) }}</dd>
                <dt>Plus de 60 jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['tranche_plus_60']) }}</dd>
                <dt>Non échu</dt><dd class="money">{{ \App\Support\Montant::afficher($s['non_echu']) }}</dd>
                <dt>Crédits clients</dt><dd class="money">{{ \App\Support\Montant::afficher($s['credit']) }}</dd>
                <dt>Écart total dû</dt><dd class="money">{{ \App\Support\Montant::afficher($rapport['total']['controle_du']) }}</dd>
            </dl>
        </div>
    </section>
    <section>
        <h2>Trésorerie et fournisseurs</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Reçu non déposé</dt><dd class="money">{{ \App\Support\Montant::afficher($s['non_depose']) }}</dd>
                <dt>Encaissé cette semaine</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_semaine']) }}</dd>
                <dt>Semaine précédente</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_semaine_precedente']) }}</dd>
                <dt>30 derniers jours</dt><dd class="money">{{ \App\Support\Montant::afficher($s['encaisse_30_jours']) }}</dd>
                <dt>Dettes fournisseurs</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_restant']) }}</dd>
                <dt>Dont en retard</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_retard']) }}</dd>
                <dt>Échéances proches</dt><dd class="money">{{ \App\Support\Montant::afficher($s['fournisseurs_proche']) }}</dd>
            </dl>
        </div>
    </section>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Commercial, opérations, stocks et résiliations</span><small>Indicateurs complémentaires</small></summary>
    <div class="ft-accordion-body-020h">
<div class="holding-sections">
    <section>
        <h2>Suivi des opérations</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Clients</dt><dd>{{ $rapport['total']['compteurs']['clients'] }}</dd>
                <dt>Réclamations ouvertes</dt><dd>{{ $rapport['total']['compteurs']['reclamations_ouvertes'] }}</dd>
                <dt>Relances à effectuer</dt><dd>{{ $rapport['total']['compteurs']['relances_a_faire'] }}</dd>
                <dt>Promesses dépassées</dt><dd>{{ $rapport['total']['compteurs']['promesses_depassees'] }}</dd>
                <dt>Proformas validées {{ $annee }}</dt><dd>{{ $n['proformas_validees'] }}</dd>
                <dt>CA signé HT {{ $annee }}</dt><dd class="money">{{ \App\Support\Montant::afficher($n['ca_signe_ht']) }}</dd>
                <dt>Taux de recouvrement</dt><dd>{{ $n['taux_recouvrement'] === null ? 'Non calculable' : $n['taux_recouvrement'].' %' }}</dd>
            </dl>
        </div>
    </section>
    <section>
        <h2>Stock et résiliations</h2>
        <div class="detail-panel holding-panel">
            <dl class="detail-list">
                <dt>Stock valorisé (achat)</dt><dd class="money">{{ \App\Support\Montant::afficher($s['stock_valeur']) }}</dd>
                <dt>Articles sous seuil</dt><dd>{{ $rapport['total']['compteurs']['articles_sous_seuil'] }}</dd>
                <dt>Articles en rupture</dt><dd>{{ $rapport['total']['compteurs']['articles_rupture'] }}</dd>
                <dt>Articles sans prix d'achat</dt><dd>{{ $rapport['total']['compteurs']['articles_non_valorises'] }}</dd>
                <dt>Résiliations {{ $annee }}</dt><dd>{{ $rapport['total']['compteurs']['resiliations'] }}</dd>
                @foreach($rapport['total']['resiliations_trimestres'] as $trimestre => $nombre)
                    <dt>T{{ $trimestre }}</dt><dd>{{ $nombre }} résiliation(s)</dd>
                @endforeach
            </dl>
        </div>
    </section>
</div>
    </div>
</details>


<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Évolution mensuelle comparée — groupe</span><small>N / N-1</small></summary>
    <div class="ft-accordion-body-020h">
<p class="muted">Facturé TTC hors reprises et encaissé hors rejets, par date d'écriture. Années {{ $annee }} et {{ $annee - 1 }}.</p>
<div class="table-scroll holding-table">
    <table>
        <thead><tr><th>Mois</th><th class="money">Facturé {{ $annee }}</th><th class="money">Facturé {{ $annee - 1 }}</th><th class="money">Encaissé {{ $annee }}</th><th class="money">Encaissé {{ $annee - 1 }}</th></tr></thead>
        <tbody>
        @foreach($rapport['mensuel'] as $mois)
            <tr><td>{{ sprintf('%02d', $mois['mois']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['facture_n']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['facture_n1']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['encaisse_n']) }}</td>
                <td class="money">{{ \App\Support\Montant::afficher($mois['encaisse_n1']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
</div>
    </div>
</details>

<details class="ft-accordion-020h holding-accordion-020i">
    <summary class="ft-accordion-summary-020h"><span>Méthodologie et limites des données</span><small>À consulter</small></summary>
    <div class="ft-accordion-body-020h">
<p class="muted holding-note">Données au {{ $rapport['date_situation'] }} : la balance âgée, les dettes fournisseurs, les stocks et le suivi sont des situations actuelles, non des photographies historiques de l'année filtrée. Les paiements fournisseurs sont cumulés par facture dans le schéma actuel ; leur évolution mensuelle n'est donc pas calculable de manière fiable. Les vues de recouvrement et de stock nécessitent encore validation métier. Le CA signé est exprimé hors taxe. Aucun montant fictif n'est ajouté pour les sociétés absentes.</p>
    </div>
</details>
@endsection
