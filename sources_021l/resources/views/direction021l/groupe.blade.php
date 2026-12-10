@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021l.css') }}?v=1">
<main class="d21">
    <header class="d21-header"><div><p class="d21-kicker">FORTITUDE PARTNERS · HOLDING</p><h1>Comparatif de direction</h1>
        <p>Comparaison des sociétés actives pour {{ $annee }}. Les soldes de créances, le stock et le SAV sont des situations à date.</p></div>
        <form method="get" action="{{ route('direction021l.groupe') }}" class="d21-filter"><label for="annee">Exercice</label>
            <input id="annee" type="number" name="annee" min="2020" max="2100" value="{{ $annee }}" required><button type="submit">Afficher</button></form></header>
    <section class="d21-grid" aria-label="Synthèse Holding">
        <article class="d21-card"><span>Facturation globale HT</span><strong>{{ number_format((float)$totaux['facture_ht'],0,',',' ') }} Ar</strong><small>Somme intersociétés, hors reprises</small></article>
        <article class="d21-card"><span>Encaissements crédités TTC</span><strong>{{ number_format((float)$totaux['encaisse_credite'],0,',',' ') }} Ar</strong><small>Flux de l'exercice</small></article>
        <article class="d21-card"><span>Créances échues · à date</span><strong>{{ number_format((float)$totaux['impaye_echu'],0,',',' ') }} Ar</strong><small>Toutes années confondues</small></article>
        <article class="d21-card"><span>Somme des résultats provisoires HT</span><strong>{{ number_format((float)$totaux['resultat_provisoire'],0,',',' ') }} Ar</strong><small>Somme brute non consolidée comptablement, sans élimination intragroupe</small></article>
    </section>
    <section class="d21-panel"><h2>Comparaison par société</h2>
        <p class="d21-note">Données brutes par entité, non retraitées des opérations internes au groupe. Les revenus contractuels perdus sont des estimations mensuelles attribuées.</p>
        <div class="d21-scroll"><table><thead><tr><th>Société</th><th>Facturé HT</th><th>Crédité TTC</th><th>Créances échues</th><th>Résultat provisoire HT</th><th>Proformas validées HT</th><th>Résiliations</th><th>Matériel chez clients</th></tr></thead><tbody>
        @forelse($rapports as $r)<tr><th scope="row">{{ $r['nom'] }} <small>{{ $r['code'] }}</small></th>
            <td>{{ number_format((float)$r['data']['facture_ht'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['encaisse_credite'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['impaye_echu'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['resultat_provisoire'],0,',',' ') }}</td>
            <td>{{ number_format((float)$r['data']['production_validee_ht'],0,',',' ') }}</td>
            <td>{{ $r['data']['resiliations'] }}</td><td>{{ number_format((float)$r['data']['materiel_installe'],2,',',' ') }}</td></tr>
        @empty<tr><td colspan="8">Aucune société active.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <details class="d21-panel"><summary>Risques et actions prioritaires <small>Stock · Retours · SAV · Qualité</small></summary><div class="d21-inner d21-scroll">
        <table><thead><tr><th>Société</th><th>Alertes stock</th><th>Dossiers en restitution</th><th>Tickets SAV ouverts</th><th>Proformas sans attribution</th><th>Pièces non classées résultat</th></tr></thead><tbody>
        @foreach($rapports as $r)<tr><th>{{ $r['nom'] }}</th><td>{{ $r['data']['articles_alerte'] }}</td><td>{{ $r['data']['dossiers_restitution'] }}</td><td>{{ $r['data']['tickets_ouverts'] }}</td><td>{{ $r['data']['proformas_non_attribuees'] }}</td>
            <td>{{ $r['data']['factures_fournisseur_non_classees'] + $r['data']['avoirs_non_classes'] }}</td></tr>@endforeach
        </tbody></table>
        <p class="d21-note">Un dossier de résiliation validé mais non clôturé n'indique pas à lui seul combien de matériels sont à récupérer.</p>
    </div></details>
    <details class="d21-panel"><summary>Principes de comparaison <small>Lire avant toute décision comptable</small></summary><div class="d21-inner">
        <p>La vue Holding ne constitue pas des comptes consolidés : les transactions intragroupe ne sont pas éliminées. La somme des résultats de gestion reste provisoire.</p>
        <p>Les encaissements sont TTC et datés du crédit, les factures et proformas sont HT et datées de leur émission ou validation ; leur différence ne représente pas une marge.</p>
        <p>Les stocks, les créances et les tickets ouverts sont consultés à date et ne décrivent pas nécessairement leur situation à la fin de l'exercice sélectionné.</p>
    </div></details>
</main>
@endsection
