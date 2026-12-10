@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021l.css') }}?v=1">
<main class="d21">
    <header class="d21-header">
        <div><p class="d21-kicker">FORTITUDE · PILOTAGE DE DIRECTION</p><h1>{{ $nomSociete }}</h1>
            <p>Vue synthétique par société · exercice {{ $annee }}. Les flux, les créances et le résultat ne sont pas interchangeables.</p></div>
        <form method="get" action="{{ route('direction021l.index') }}" class="d21-filter"><label for="annee">Exercice</label>
            <input id="annee" type="number" name="annee" min="2020" max="2100" value="{{ $annee }}" required><button type="submit">Afficher</button></form>
    </header>

    <section class="d21-grid" aria-label="Indicateurs de direction">
        <article class="d21-card"><span>CA facturé HT · {{ $annee }}</span><strong>{{ number_format((float)$rapport['facture_ht'],0,',',' ') }} Ar</strong><small>Factures hors reprise de soldes Sage</small></article>
        <article class="d21-card"><span>Encaissements crédités · TTC</span><strong>{{ number_format((float)$rapport['encaisse_credite'],0,',',' ') }} Ar</strong><small>Crédits datés sur l'exercice, hors rejetés et dépôts non crédités</small></article>
        <article class="d21-card"><span>Créances échues · à ce jour</span><strong>{{ number_format((float)$rapport['impaye_echu'],0,',',' ') }} Ar</strong><small>Toutes années, situation actuelle</small></article>
        <article class="d21-card"><span>Résultat de gestion provisoire · HT</span><strong>{{ number_format((float)$rapport['resultat_provisoire'],0,',',' ') }} Ar</strong><small>Non certifié, selon les écritures classées dans Fortitude</small></article>
    </section>

    <section class="d21-panel">
        <div class="d21-panel-head"><div><h2>Évolution du chiffre d'affaires facturé HT</h2>
            <p>Répartition mensuelle des factures de l'exercice, sans reprises historiques.</p></div>
            <span class="d21-stat">N-1 : {{ number_format((float)$rapport['facture_precedent_ht'],0,',',' ') }} Ar
                @if($rapport['variation_facture']!==null) · {{ number_format($rapport['variation_facture'],1,',',' ') }} % @endif</span></div>
        <div class="d21-chart" role="img" aria-label="Montants facturés HT par mois de janvier à décembre {{ $annee }}">
        @foreach($rapport['mois'] as $m)
            <div class="d21-col" title="{{ $m['label'] }}/{{ $annee }} : {{ number_format((float)$m['ht'],0,',',' ') }} Ar">
                <span>{{ number_format((float)$m['ht'],0,',',' ') }}</span>
                <div class="d21-track"><div class="d21-bar" style="height: {{ min(100, max(0, round((float)$m['ht'] / $maximum * 100))) }}%"></div></div>
                <small>{{ $m['label'] }}</small></div>
        @endforeach
        </div>
    </section>

    <section class="d21-grid d21-grid-secondary" aria-label="Exploitation et commerce">
        <article class="d21-card"><span>Proformas validées HT</span><strong>{{ number_format((float)$rapport['production_validee_ht'],0,',',' ') }} Ar</strong><small>Dont attribuées : {{ number_format((float)$rapport['production_attribuee_ht'],0,',',' ') }} Ar</small></article>
        <article class="d21-card"><span>Résiliations confirmées · {{ $annee }}</span><strong>{{ $rapport['resiliations'] }}</strong><small>Revenu récurrent exposé attribué : {{ number_format((float)$rapport['recurrent_expose_mensuel'],0,',',' ') }} Ar HT/mois</small></article>
        <article class="d21-card"><span>Matériel encore chez les clients</span><strong>{{ number_format((float)$rapport['materiel_installe'],2,',',' ') }}</strong><small>Unités cumulées, articles et sites confondus</small></article>
        <article class="d21-card"><span>Alertes de stock</span><strong>{{ $rapport['articles_alerte'] }}</strong><small>Articles actifs au seuil ou en dessous</small></article>
        <article class="d21-card"><span>Restitutions à suivre</span><strong>{{ $rapport['dossiers_restitution'] }}</strong><small>Dossiers validés non clôturés ; ce n'est pas une quantité de matériel</small></article>
        <article class="d21-card"><span>Tickets SAV ouverts / en cours</span><strong>{{ $rapport['tickets_ouverts'] }}</strong><small>Situation opérationnelle actuelle</small></article>
    </section>

    <details class="d21-panel"><summary>Trésorerie et recouvrement <small>Détails et accès aux pièces</small></summary><div class="d21-inner">
        <div class="d21-metrics"><p><span>Décaissements réellement déclarés TTC · année</span><strong>{{ number_format((float)$rapport['decaisse_ttc'],0,',',' ') }} Ar</strong></p>
            <p><span>Total encore dû · toutes années, à ce jour</span><strong>{{ number_format((float)$rapport['total_du'],0,',',' ') }} Ar</strong></p></div>
        <p class="d21-note">Les encaissements crédités moins les décaissements déclarés ne constituent ni un solde bancaire certifié ni un bénéfice.</p>
        @if(\App\Support\AccesTresorerie::voir(auth()->user()))
            <a href="{{ route('tresorerie021g.index') }}">Soldes et rapprochements</a> ·
            <a href="{{ route('resultats021h.index',['annee'=>$annee]) }}">Résultat détaillé</a>
        @endif
        @can('viewAny',\App\Models\RecouvrementDossier::class)
            · <a href="{{ route('pilotage021c.index',['annee'=>$annee]) }}">Créances et recouvrement</a>
        @endcan
    </div></details>

    <details class="d21-panel"><summary>Stock et résiliations <small>Disponibilités, inventaire et retours</small></summary><div class="d21-inner">
        <div class="d21-metrics"><p><span>Valeur indicative du stock au dépôt</span><strong>{{ number_format((float)$rapport['stock_valeur_indicative'],0,',',' ') }} Ar</strong></p>
            <p><span>Articles avec stock positif sans prix d'achat</span><strong>{{ $rapport['articles_sans_prix'] }}</strong></p></div>
        <p class="d21-note">Valeur indicative = quantités disponibles × prix d'achat renseignés ; ce n'est pas une valorisation comptable des stocks. Une résiliation ne provoque pas à elle seule un retour physique.</p>
        @if(\App\Support\AccesStock021I::voir(auth()->user()))
            <a href="{{ route('stock021i.index') }}">Stock et matériel par client</a> · <a href="{{ route('resiliations021j.index') }}">Résiliations et retours</a>
        @endif
    </div></details>

    <details class="d21-panel"><summary>Performance des commerciaux <small>8 premiers selon production HT attribuée</small></summary><div class="d21-inner d21-scroll">
        <p class="d21-note">L'attribution concerne les proformas validées, pas les encaissements. {{ $rapport['proformas_non_attribuees'] }} proforma(s) non attribuée(s).</p>
        <table><thead><tr><th>Commercial</th><th>Production validée HT</th><th>Objectif HT</th><th>Réalisation</th><th>Contrats démarrés</th><th>Résiliations</th></tr></thead><tbody>
        @forelse($rapport['commerciaux'] as $c)<tr><th>{{ $c->nom }}</th><td>{{ number_format((float)$c->proformas_ht + (float)$c->natifs_ht,0,',',' ') }} Ar</td>
            <td>{{ number_format((float)$c->objectif_ht,0,',',' ') }} Ar</td><td>{{ $c->taux_objectif===null ? '—' : number_format($c->taux_objectif,1,',',' ').' %' }}</td>
            <td>{{ $c->contrats }}</td><td>{{ $c->resiliations }}</td></tr>
        @empty<tr><td colspan="6">Aucun commercial enregistré dans cette société.</td></tr>@endforelse
        </tbody></table>
        @if(\App\Support\AccesPerformance021K::voir(auth()->user()))<p><a href="{{ route('performance021k.index',['du'=>$annee.'-01','au'=>$annee.'-12']) }}">Analyse commerciale complète</a></p>@endif
    </div></details>

    <details class="d21-panel"><summary>Fiabilité et définitions des données <small>Limitations du reporting</small></summary><div class="d21-inner">
        <p><strong>Écritures à classer dans le résultat :</strong> {{ $rapport['factures_fournisseur_non_classees'] }} facture(s) fournisseur et {{ $rapport['avoirs_non_classes'] }} avoir(s). Le résultat est provisoire et ne doit jamais être assimilé à un résultat net certifié.</p>
        <p><strong>Facturation :</strong> montants HT des factures émises sur l'année. <strong>Encaissements :</strong> crédits TTC reçus sur l'année, potentiellement liés à d'autres millésimes de facturation.</p>
        <p><strong>Créances :</strong> solde à date, toutes années confondues. <strong>Commercial :</strong> proformas validées, distinctes des factures et des fonds encaissés.</p>
        <p><strong>Stock :</strong> quantités réellement enregistrées dans les mouvements ; l'affectation au contrat individuel doit être contrôlée lorsque plusieurs contrats partagent un site.</p>
    </div></details>
</main>
@endsection
