@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021f.css') }}?v=1">
@php
    $montant = static fn ($val) => \App\Support\Montant::afficher((string)$val);
    $categories = \App\Support\CategoriesDecaissements021F::LIBELLES;
    $modes = \App\Support\CategoriesDecaissements021F::MODES;
@endphp
<header class="t021f-head">
    <div><p class="t021f-eye">FINANCE / FLUX CONSTATÉS</p><h1>Décaissements & entrées enregistrées</h1>
        <p>Une vue courte pour la direction, les pièces et les catégories dans les rubriques détaillées.</p></div>
    <a href="{{ route('tresorerie.index') }}">Prévisions 7 / 30 / 90 jours</a>
</header>
<form class="t021f-filters" method="get" action="{{ route('tresorerie021f.index') }}">
    <label>Du <input type="date" name="du" value="{{ $du }}" required></label>
    <label>Au <input type="date" name="au" value="{{ $au }}" required></label>
    <button type="submit">Actualiser</button>
</form>
@if($errors->any())
    <div role="alert" class="t021f-error"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
@endif
<div class="t021f-kpis">
    <article><span>Entrées déclarées créditées</span><strong>{{ $montant($rapport['entrees_creditees']) }}</strong><small>Encaissements V2 « crédité » datés de la période</small></article>
    <article><span>Décaissements saisis</span><strong>{{ $montant($rapport['sorties']) }}</strong><small>{{ $rapport['nombre_sorties'] }} sortie(s) non annulée(s)</small></article>
    <article><span>Différence indicative</span><strong>{{ $montant($rapport['net_indicatif']) }}</strong><small>Crédités déclarés − sorties saisies</small></article>
    <article><span>Reçus non encore crédités</span><strong>{{ $montant(\Brick\Math\BigDecimal::of($rapport['encaissements_non_deposes'])->plus($rapport['encaissements_deposes'])) }}</strong><small>Reçus non déposés et déposés ; hors différence</small></article>
</div>
<p class="t021f-warning"><strong>Lecture financière :</strong> la différence affichée n'est ni un bénéfice, ni un solde bancaire, ni un résultat comptable. La date d'encaissement V2 peut différer de la date de crédit bancaire. Les sorties sont déclarées, non rapprochées à un relevé. Aucun solde initial bancaire n'est encore enregistré.</p>
<details class="t021f-section">
    <summary><span>Répartition des sorties par catégorie</span><small>Comprendre où part l'argent</small></summary>
    <div class="t021f-body"><div class="t021f-table"><table>
        <thead><tr><th>Catégorie</th><th class="t021f-number">Nombre</th><th class="t021f-number">Montant sorti</th></tr></thead>
        <tbody>@forelse($rapport['categories'] as $ligne)
            <tr><td>{{ $categories[$ligne->categorie] ?? $ligne->categorie }}</td><td class="t021f-number">{{ $ligne->nombre }}</td><td class="t021f-number">{{ $montant($ligne->montant) }}</td></tr>
        @empty<tr><td colspan="3">Aucune sortie enregistrée pour cette période.</td></tr>@endforelse</tbody>
    </table></div></div>
</details>
<details class="t021f-section">
    <summary><span>Journal des décaissements</span><small>Pièces, bénéficiaires, comptes et annulations</small></summary>
    <div class="t021f-body">
        <p class="t021f-note">Les annulations restent dans le journal pour conserver la traçabilité. Les sorties sans compte affecté ne permettent pas encore de reconstituer un solde bancaire.</p>
        <div class="t021f-table"><table>
            <thead><tr><th>Date</th><th>Référence / pièce</th><th>Bénéficiaire et motif</th><th>Catégorie</th><th>Compte / mode</th><th class="t021f-number">Montant</th><th>État</th><th>Action</th></tr></thead>
            <tbody>@forelse($lignes as $ligne)
                <tr><td>{{ \Illuminate\Support\Carbon::parse($ligne->date_paiement)->format('d/m/Y') }}</td>
                    <td>{{ $ligne->reference }}<small>{{ $ligne->reference_piece ?: '—' }}</small></td>
                    <td>{{ $ligne->beneficiaire }}<small>{{ $ligne->libelle }}</small></td>
                    <td>{{ $categories[$ligne->categorie] ?? $ligne->categorie }}</td>
                    <td>{{ $ligne->compte ?: 'Non affecté' }}<small>{{ $modes[$ligne->mode_paiement] ?? $ligne->mode_paiement }}</small></td>
                    <td class="t021f-number">{{ $montant($ligne->montant) }}</td>
                    <td>{{ $ligne->statut === 'actif' ? 'Enregistré' : 'Annulé' }}</td>
                    <td>@if($peutEcrire && $ligne->statut === 'actif')
                        <form action="{{ route('tresorerie021f.annuler', $ligne->id) }}" method="post" onsubmit="return confirm('Annuler cette sortie ? La ligne restera dans le journal.');">@csrf @method('PATCH')<button class="t021f-link" type="submit">Annuler</button></form>
                        @else — @endif</td>
                </tr>
            @empty<tr><td colspan="8">Aucune ligne sur la période sélectionnée.</td></tr>@endforelse</tbody>
        </table></div>
        <div class="t021f-pagination">{{ $lignes->links() }}</div>
    </div>
</details>
@if($peutEcrire)
<details class="t021f-section" @if($errors->any()) open @endif>
    <summary><span>Enregistrer une dépense déjà payée</span><small>Saisie tracée, sans modification des factures V2</small></summary>
    <div class="t021f-body">
        <p class="t021f-note">Saisir uniquement une sortie effectivement réalisée, jamais une prévision. Une facture fournisseur liée reste inchangée : l'imputation comptable sera traitée dans une étape de rapprochement.</p>
        <form class="t021f-form" method="post" action="{{ route('tresorerie021f.store') }}">@csrf
            <label>Référence unique <input required maxlength="60" name="reference" value="{{ old('reference') }}"></label>
            <label>Date du paiement <input required type="date" max="{{ now()->toDateString() }}" name="date_paiement" value="{{ old('date_paiement',now()->toDateString()) }}"></label>
            <label>Bénéficiaire <input required maxlength="160" name="beneficiaire" value="{{ old('beneficiaire') }}"></label>
            <label>Motif <input required maxlength="200" name="libelle" value="{{ old('libelle') }}"></label>
            <label>Montant payé (Ar) <input required type="number" name="montant" step="0.01" min="0.01" value="{{ old('montant') }}"></label>
            <label>Catégorie <select name="categorie" required><option value="">Choisir…</option>@foreach($categories as $code=>$libelle)
                <option value="{{ $code }}" @selected(old('categorie') === $code)>{{ $libelle }}</option>@endforeach</select></label>
            <label>Mode de paiement <select name="mode_paiement" required><option value="">Choisir…</option>@foreach($modes as $code=>$libelle)
                <option value="{{ $code }}" @selected(old('mode_paiement') === $code)>{{ $libelle }}</option>@endforeach</select></label>
            <label>Compte / caisse <select name="compte_id"><option value="">Non affecté</option>@foreach($comptes as $c)
                <option value="{{ $c->id }}" @selected((string)old('compte_id') === (string)$c->id)>{{ $c->libelle }} ({{ $c->type }})</option>@endforeach</select></label>
            <label>Facture fournisseur liée (indicatif seulement) <select name="fournisseur_facture_id"><option value="">Aucune</option>@foreach($fournisseurs as $f)
                <option value="{{ $f->id }}" @selected((string)old('fournisseur_facture_id') === (string)$f->id)>{{ $f->reference }} — {{ $f->fournisseur }}</option>@endforeach</select></label>
            <label>Référence de justificatif <input maxlength="100" name="reference_piece" value="{{ old('reference_piece') }}"></label>
            <label class="t021f-wide">Observation <textarea maxlength="3000" name="observations">{{ old('observations') }}</textarea></label>
            <div class="t021f-wide"><button type="submit">Enregistrer le décaissement</button></div>
        </form>
    </div>
</details>
@endif
<details class="t021f-section">
    <summary><span>Contrôles et limites du suivi</span><small>Comment interpréter les montants</small></summary>
    <div class="t021f-body">
        <p>Sorties sans compte affecté sur cette période : <strong>{{ $montant($rapport['sans_compte']) }}</strong>.</p>
        <p>Encaissements V2 « déposé » mais pas encore « crédité » : <strong>{{ $montant($rapport['encaissements_deposes']) }}</strong>. Reçus non déposés : <strong>{{ $montant($rapport['encaissements_non_deposes']) }}</strong>.</p>
        <p>Les encaissements V2 ne possèdent pas de date de crédit bancaire indépendante : le graphique et la différence utilisent leur date d'encaissement enregistrée. Les décaissements saisis ici ne mettent pas à jour le cumul payé des fournisseurs.</p>
        <p><strong>Prochaine étape :</strong> soldes d'ouverture, rapprochements bancaires et règlements fournisseurs datés ; puis compte de résultat comptable séparé.</p>
    </div>
</details>
@endsection
