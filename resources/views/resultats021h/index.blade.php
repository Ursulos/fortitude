@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021h.css') }}?v=1">
@php
    $argent = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<div class="rh-container">
    <header class="rh-heading">
        <div><p class="rh-eyebrow">FINANCE / RENTABILITÉ</p><h1>Compte de résultat de gestion</h1>
            <p>Lecture annuelle des produits facturés et des charges comptabilisées, hors flux de trésorerie.</p></div>
        <a href="{{ route('tresorerie021g.index') }}">Consulter les soldes de trésorerie</a>
    </header>
    <div class="rh-warning" role="note"><strong>Résultat partiel, non certifié.</strong>
        Les factures clients sont comptées à leur date de facturation et en HT. Les charges, autres produits et réductions sont comptés seulement après saisie HT dans ce journal. Les factures fournisseurs TTC et les décaissements ne sont jamais comptés automatiquement comme charges. Ce tableau n'est ni un bénéfice net, ni un compte de résultat comptable officiel.</div>
    @if(session('succes'))<p class="rh-success" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="rh-errors" role="alert"><strong>Corriger la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form action="{{ route('resultats021h.index') }}" method="get" class="rh-filter"><label for="annee-rh">Exercice</label><input id="annee-rh" name="annee" type="number" min="2020" max="2100" value="{{ $annee }}" required><button>Actualiser</button></form>
    <div class="rh-kpis">
        <article><span>Factures clients HT (émises)</span><strong>{{ $argent($bilan['total']['ventes']) }} <small>Ar</small></strong></article>
        <article><span>Autres produits HT saisis</span><strong>{{ $argent($bilan['total']['autres']) }} <small>Ar</small></strong></article>
        <article><span>Charges HT saisies</span><strong>{{ $argent($bilan['total']['charges']) }} <small>Ar</small></strong></article>
        <article><span>Solde de gestion partiel</span><strong>{{ $argent($bilan['total']['indicateur']) }} <small>Ar</small></strong><small>Après réductions HT : {{ $argent($bilan['total']['reductions']) }} Ar</small></article>
    </div>
    <div class="rh-alert"><strong>Éléments à examiner avant toute interprétation :</strong>
        <span>{{ $bilan['fournisseursSansClassement'] }} facture(s) fournisseur de l'exercice non rattachée(s) à une écriture de charge.</span>
        <span>{{ $bilan['avoirsSansClassement'] }} avoir(s) client de l'exercice non rattaché(s) à une réduction HT.</span>
        <p>Les salaires, amortissements, provisions, régularisations, taxes hors TVA et opérations intersociétés doivent également être contrôlés. Une facture fournisseur peut être un investissement plutôt qu'une charge.</p>
    </div>
    <section class="rh-card" aria-labelledby="rh-chart-title">
        <h2 id="rh-chart-title">Produits et charges par mois — {{ $annee }}</h2>
        <div class="rh-legend"><span class="rh-income">Produits facturés et saisis</span><span class="rh-expense">Charges et réductions saisies</span></div>
        <div class="rh-chart" role="img" aria-label="Comparaison mensuelle des produits et charges, données détaillées dans la section suivante">
            @foreach($bilan['mois'] as $m)
                <div class="rh-col"><div class="rh-bars">
                    <div class="rh-bar rh-bar-income" style="height:{{ max(0, min(100, ((float)$m['ventes'] + (float)$m['autres']) / $maxGraph * 100)) }}%" title="Produits : {{ $argent($m['produits']) }} Ar"></div>
                    <div class="rh-bar rh-bar-expense" style="height:{{ max(0, min(100, ((float)$m['charges'] + (float)$m['reductions']) / $maxGraph * 100)) }}%" title="Charges et réductions : {{ $argent($m['sorties']) }} Ar"></div>
                </div><small>{{ str_pad((string)$m['mois'],2,'0',STR_PAD_LEFT) }}</small></div>
            @endforeach
        </div>
    </section>
    <details class="rh-section"><summary>Évolution mensuelle détaillée <small>12 mois · montants HT</small></summary><div class="rh-body rh-table"><table><thead><tr><th>Mois</th><th>Facturé HT</th><th>Autres produits</th><th>Réductions HT</th><th>Charges HT</th><th>Solde partiel</th></tr></thead><tbody>
        @foreach($bilan['mois'] as $m)<tr><td>{{ str_pad((string)$m['mois'],2,'0',STR_PAD_LEFT) }}/{{ $annee }}</td><td>{{ $argent($m['ventes']) }}</td><td>{{ $argent($m['autres']) }}</td><td>{{ $argent($m['reductions']) }}</td><td>{{ $argent($m['charges']) }}</td><td>{{ $argent($m['indicateur']) }}</td></tr>@endforeach
    </tbody></table></div></details>
    <details class="rh-section"><summary>Ventilation des charges <small>Catégories des écritures HT</small></summary><div class="rh-body rh-table"><table><thead><tr><th>Nature</th><th>Montant HT (Ar)</th></tr></thead><tbody>
        @forelse($bilan['categories'] as $code=>$valeur)<tr><td>{{ \App\Services\CompteResultat021H::CATEGORIES[$code] ?? $code }}</td><td>{{ $argent($valeur) }}</td></tr>@empty<tr><td colspan="2">Aucune charge constatée dans ce journal.</td></tr>@endforelse
    </tbody></table></div></details>
    <details class="rh-section" @if($errors->any()) open @endif><summary>Journal des écritures de gestion <small>Saisie manuelle et pièces justificatives</small></summary><div class="rh-body">
        <p>Ne ressaisissez pas les factures clients : elles sont intégrées automatiquement. Une sortie bancaire n'est pas nécessairement une charge. Une écriture liée à une pièce fournisseur ou à un avoir est autorisée une seule fois à l'état actif.</p>
        <div class="rh-table"><table><thead><tr><th>Date</th><th>Référence</th><th>Type / catégorie</th><th>Libellé</th><th>Montant HT</th><th>Pièce</th><th>État</th><th></th></tr></thead><tbody>
        @forelse($lignes as $l)<tr><td>{{ $l->date_comptable }}</td><td>{{ $l->reference }}</td><td>{{ \App\Support\ResultatGestion021H::nomType($l->type) }} · {{ \App\Services\CompteResultat021H::CATEGORIES[$l->categorie] ?? $l->categorie }}</td><td>{{ $l->libelle }}</td><td>{{ $argent($l->montant_ht) }}</td><td>{{ $l->reference_piece ?? '—' }}</td><td>{{ $l->statut }}</td><td>
            @if($peutEcrire && $l->statut==='actif')<form method="post" action="{{ route('resultats021h.annuler',$l->id) }}">@csrf @method('PATCH')<input name="motif_annulation" type="text" minlength="5" maxlength="200" required aria-label="Motif de l'annulation" placeholder="Motif d'annulation"><button type="submit">Annuler</button></form>@endif
        </td></tr>@empty<tr><td colspan="8">Aucune écriture pour cet exercice.</td></tr>@endforelse
        </tbody></table></div>
        {{ $lignes->links() }}
        @if($peutEcrire)
        <details class="rh-nested" @if($errors->any()) open @endif><summary>Ajouter une écriture de gestion</summary>
            <form method="post" action="{{ route('resultats021h.store') }}" class="rh-form">@csrf
                <label>Date comptable<input type="date" name="date_comptable" value="{{ old('date_comptable',now()->toDateString()) }}" max="{{ now()->toDateString() }}" required></label>
                <label>Référence unique<input name="reference" maxlength="80" value="{{ old('reference') }}" required></label>
                <label>Type<select name="type" required>
                    @foreach(['charge'=>'Charge HT','autre_produit'=>'Autre produit HT','reduction_ventes_ht'=>'Réduction de ventes HT'] as $key=>$nom)<option value="{{ $key }}" @selected(old('type','charge')===$key)>{{ $nom }}</option>@endforeach
                </select></label>
                <label>Catégorie<select name="categorie" required>
                    @foreach(\App\Services\CompteResultat021H::CATEGORIES as $key=>$nom)<option value="{{ $key }}" @selected(old('categorie','achat')===$key)>{{ $nom }}</option>@endforeach
                </select><small>La catégorie doit correspondre au type sélectionné.</small></label>
                <label>Montant HT (Ar)<input name="montant_ht" type="number" min="0.01" step="0.01" value="{{ old('montant_ht') }}" required></label>
                <label>Libellé<input name="libelle" maxlength="200" value="{{ old('libelle') }}" required></label>
                <label>Source<select name="source_type"><option value="aucune">Écriture libre / pièce externe</option><option value="facture_fournisseur">Facture fournisseur</option><option value="avoir_client">Avoir client</option></select></label>
                <label>Identifiant de la pièce source<input type="number" name="source_id" min="1" value="{{ old('source_id') }}" list="rh-pieces" placeholder="ID exact, facultatif pour une écriture libre"><small>Sélectionner le type de source correspondant.</small></label>
                <datalist id="rh-pieces">
                    @foreach($fournisseurs as $f)<option value="{{ $f->id }}" label="Fournisseur : {{ $f->reference }} · {{ $f->fournisseur }}"></option>@endforeach
                    @foreach($avoirs as $a)<option value="{{ $a->id }}" label="Avoir : {{ $a->numero }}"></option>@endforeach
                </datalist>
                <label>Référence du justificatif<input name="reference_piece" maxlength="120" value="{{ old('reference_piece') }}"></label>
                <div class="rh-full"><p>Pour une source liée, utiliser l'ID présent dans Fortitude. Le montant HT doit être déterminé sur la pièce ; la TVA et les investissements ne se traitent pas comme des charges HT automatiquement.</p><button type="submit">Enregistrer l'écriture</button></div>
            </form>
        </details>
        @endif
    </div></details>
    <details class="rh-section"><summary>Méthode et limites du résultat <small>À lire avant toute décision</small></summary><div class="rh-body">
        <p><strong>Ventes :</strong> factures clients de l'année, origine « facture », montant HT brut, indépendamment du paiement. Les reprises Sage sont exclues.</p>
        <p><strong>Réductions :</strong> seule une écriture manuelle « réduction de ventes HT » impacte l'indicateur. Les avoirs enregistrés en TTC ne peuvent pas être convertis systématiquement en HT sans connaître leur ventilation de TVA.</p>
        <p><strong>Charges :</strong> écriture datée de constatation HT, distincte de la date du paiement. Les factures fournisseurs et les décaissements ne sont jamais additionnés une seconde fois. Les immobilisations, remboursements d'emprunts et virements ne sont pas automatiquement des charges.</p>
        <p><strong>Complétude :</strong> vérifier salaires, charges sociales, taxes, amortissements, régularisations, provisions, revenus non facturés et opérations internes. Les rattachements à des pièces servent au contrôle ; ils ne certifient pas l'exhaustivité.</p>
        <p>Le solde partiel est une aide au pilotage, pas une certification comptable. Pour un bénéfice net officiel, prévoir le grand livre, les écritures comptables complètes et la validation d'un comptable.</p>
    </div></details>
</div>
@endsection
