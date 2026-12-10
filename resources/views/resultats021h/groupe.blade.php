@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021h.css') }}?v=1">
@php
    $argent = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<div class="rh-container"><header class="rh-heading"><div><p class="rh-eyebrow">DIRECTION / GROUPE</p><h1>Comparaison des résultats de gestion</h1><p>Comparatif des sociétés sur le même exercice.</p></div><a href="{{ route('holding.index') }}">Vue Holding</a></header>
<div class="rh-warning"><strong>Comparaison indicative, non consolidée.</strong> Les sociétés peuvent présenter des écritures manquantes et les transactions intersociétés ne sont pas neutralisées. Aucune somme de groupe ne peut être présentée ici comme un bénéfice consolidé.</div>
<form method="get" action="{{ route('resultats021h.groupe') }}" class="rh-filter"><label for="rh-annee-g">Exercice</label><input type="number" name="annee" id="rh-annee-g" min="2020" max="2100" value="{{ $annee }}" required><button type="submit">Comparer</button></form>
<section class="rh-card"><h2>Sociétés du groupe — {{ $annee }}</h2><div class="rh-table"><table><thead><tr><th>Société</th><th>Facturé HT</th><th>Autres produits HT</th><th>Réductions HT</th><th>Charges HT</th><th>Solde partiel</th><th>Pièces fournisseurs non classées</th><th>Avoirs non ventilés HT</th></tr></thead><tbody>
@foreach($societes as $s)
@php
    $b=$rapports[(int)$s->id];
@endphp
<tr><td><strong>{{ $s->nom }}</strong> @unless($s->actif)<small>(inactive)</small>@endunless</td><td>{{ $argent($b['total']['ventes']) }}</td><td>{{ $argent($b['total']['autres']) }}</td><td>{{ $argent($b['total']['reductions']) }}</td><td>{{ $argent($b['total']['charges']) }}</td><td><strong>{{ $argent($b['total']['indicateur']) }}</strong></td><td>{{ $b['fournisseursSansClassement'] }}</td><td>{{ $b['avoirsSansClassement'] }}</td></tr>
@endforeach
</tbody></table></div></section>
<details class="rh-section"><summary>Ce que mesure la comparaison</summary><div class="rh-body"><p>Chaque ligne reprend la même formule par société : factures clients HT + autres produits saisis − réductions HT saisies − charges HT saisies. Il ne s'agit ni de la trésorerie, ni d'un résultat net confirmé. Les retraitements de consolidation et la vérification des écritures manquantes restent nécessaires.</p></div></details>
</div>
@endsection
