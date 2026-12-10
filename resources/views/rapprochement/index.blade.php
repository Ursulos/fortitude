@extends('layouts.app')

@section('content')
@php($monnaie = static fn ($v) => \App\Support\Montant::afficher((string) $v))
<h1>Rapprochement financier</h1>
<p class="muted">Contrôle des agrégats de la société active. Les chiffres annuels excluent les reprises de solde ; les impayés couvrent toutes les années.</p>

<form method="get" action="{{ route('rapprochement.index') }}" class="search">
    <label for="annee">Exercice</label>
    <input id="annee" name="annee" type="number" min="2000" max="2100" value="{{ $annee }}" required>
    <button type="submit">Afficher</button>
</form>

<h2>Facturation et encaissements</h2>
<div class="table-scroll">
<table>
    <thead><tr><th>Indicateur</th><th class="montant-cell">{{ $annee }}</th><th class="montant-cell">{{ $annee - 1 }}</th></tr></thead>
    <tbody>
        @foreach([
            'facture_ttc' => 'Facturé TTC (hors reprises)',
            'avoirs_imputes' => 'Avoirs imputés aux factures de l’exercice',
            'facture_net' => 'Facturé net',
            'encaisse_annee' => 'Encaissé pendant l’exercice (hors rejetés)',
            'encaisse_sur_factures' => 'Encaissé sur factures de l’exercice (toutes dates)',
            'reprises_ttc' => 'Reprises de solde (hors facturé annuel)',
        ] as $cle => $libelle)
            <tr><th scope="row">{{ $libelle }}</th><td class="montant-cell">{{ $monnaie($annuel[$cle]) }}</td><td class="montant-cell">{{ $monnaie($precedent[$cle]) }}</td></tr>
        @endforeach
        <tr><th scope="row">Nombre de factures (hors reprises)</th><td class="montant-cell">{{ $annuel['nombre_factures'] }}</td><td class="montant-cell">{{ $precedent['nombre_factures'] }}</td></tr>
    </tbody>
</table>
</div>

<h2>Situation clients à la date du jour</h2>
<div class="table-scroll"><table>
    <thead><tr><th>Indicateur</th><th class="montant-cell">Montant</th></tr></thead>
    <tbody>
    @foreach([
        'echu' => 'Impayés échus', 'non_echu' => 'Factures en cours',
        'total_du' => 'Total dû', 'credit' => 'Crédits clients disponibles',
        'tranche_0_30' => 'Tranche 0–30 jours', 'tranche_31_60' => 'Tranche 31–60 jours',
        'tranche_plus_60' => 'Tranche plus de 60 jours',
    ] as $cle => $libelle)
        <tr><th scope="row">{{ $libelle }}</th><td class="montant-cell">{{ $monnaie($situation[$cle]) }}</td></tr>
    @endforeach
    </tbody>
</table></div>

<h2>Contrôles de cohérence</h2>
<div class="table-scroll"><table>
    <thead><tr><th>Contrôle</th><th class="montant-cell">Écart / nombre</th><th>Interprétation</th></tr></thead>
    <tbody>
        <tr><td>Total dû − (échu + en cours)</td><td class="montant-cell">{{ $monnaie($situation['ecart_total']) }}</td><td>{{ $situation['ecart_total'] === '0.00' ? 'Conforme' : 'À analyser' }}</td></tr>
        <tr><td>Échu − (0–30 + 31–60 + plus de 60)</td><td class="montant-cell">{{ $monnaie($situation['ecart_tranches']) }}</td><td>{{ $situation['ecart_tranches'] === '0.00' ? 'Conforme' : 'À analyser' }}</td></tr>
        @foreach([
            'encaissements_sans_facture' => 'Encaissements avec numéro sans facture correspondante',
            'encaissements_non_rattaches' => 'Encaissements sans numéro de facture',
            'avoirs_sans_facture' => 'Avoirs liés à un numéro de facture introuvable',
            'factures_client_autre_societe' => 'Factures avec client d’une autre société',
        ] as $cle => $libelle)
            <tr><td>{{ $libelle }}</td><td class="montant-cell">{{ $anomalies[$cle] }}</td><td>{{ $anomalies[$cle] === 0 ? 'Aucun signalement' : 'À vérifier' }}</td></tr>
        @endforeach
    </tbody>
</table></div>
<p class="muted">Un encaissement sans facture peut être normal avant émission de celle-ci. Un contrôle « conforme » ne garantit pas à lui seul l’exactitude des données importées.</p>

<h2>Comparer avec les fichiers de référence</h2>
<p class="muted">Saisissez les totaux de vos fichiers pour l’année {{ $annee }}. Les impayés et le total dû correspondent à la situation du jour, toutes années confondues. Les valeurs sont comparées sans être enregistrées.</p>
<form method="post" action="{{ route('rapprochement.comparer') }}" class="rapprochement-form">
    @csrf
    <input type="hidden" name="annee" value="{{ $annee }}">
    @foreach([
        'facture_ttc' => 'Facturé TTC de l’exercice (hors reprises)',
        'encaisse_annee' => 'Encaissé de l’exercice (hors rejetés)',
        'echu' => 'Impayés échus à ce jour',
        'total_du' => 'Total dû à ce jour',
    ] as $cle => $libelle)
        <div class="rapprochement-field">
            <label for="ref_{{ $cle }}">{{ $libelle }} (Ar)</label>
            <input id="ref_{{ $cle }}" type="text" inputmode="decimal" name="{{ $cle }}" value="{{ old($cle, $references[$cle] ?? '') }}" placeholder="0.00" autocomplete="off">
            @error($cle)<p class="error">{{ $message }}</p>@enderror
        </div>
    @endforeach
    <button type="submit">Comparer les montants</button>
</form>
@if($comparaison !== [])
    <h3>Résultat de la comparaison</h3>
    <div class="table-scroll"><table>
        <thead><tr><th>Indicateur</th><th class="montant-cell">Référence</th><th class="montant-cell">Application</th><th class="montant-cell">Écart (application − référence)</th></tr></thead>
        <tbody>
        @foreach(['facture_ttc'=>'Facturé TTC','encaisse_annee'=>'Encaissé','echu'=>'Impayés échus','total_du'=>'Total dû'] as $cle => $libelle)
            @if(isset($comparaison[$cle]))
                <tr><th scope="row">{{ $libelle }}</th><td class="montant-cell">{{ $monnaie($comparaison[$cle]['reference']) }}</td><td class="montant-cell">{{ $monnaie($comparaison[$cle]['application']) }}</td><td class="montant-cell">{{ $monnaie($comparaison[$cle]['ecart']) }}</td></tr>
            @endif
        @endforeach
        </tbody>
    </table></div>
@endif
@endsection
