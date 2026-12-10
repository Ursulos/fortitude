@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021g.css') }}?v=1">
@php
    $montant = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<header class="g021-head"><div><p class="g021-eyebrow">FINANCE / COMPTE</p><h1>{{ $c->libelle }}</h1><p>Rapprochement des opérations, consultation par compte et gestion des écarts.</p></div>
    <a href="{{ route('tresorerie021g.index') }}">Tous les comptes</a></header>
@if(session('succes'))<p class="g021-success" role="status">{{ session('succes') }}</p>@endif
@if($errors->any())<div class="g021-error" role="alert"><strong>Vérifier la saisie :</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
@if(!$bilan['solde'])
    <div class="g021-card g021-solo"><h2>Définir le solde d'ouverture</h2>
        <p>Reporter un solde connu et sa date d'arrêté. Les opérations de cette date et les précédentes sont considérées intégrées à ce montant. La saisie sera verrouillée pour éviter les corrections invisibles.</p>
        @if($peutEcrire && $c->actif)
        <form class="g021-form" method="post" action="{{ route('tresorerie021g.ouverture',$compte) }}">@csrf
            <label>Date d'ouverture<input type="date" max="{{ now()->toDateString() }}" name="date_ouverture" required value="{{ old('date_ouverture') }}"></label>
            <label>Solde initial (Ar)<input name="solde" type="number" step="0.01" required value="{{ old('solde') }}"></label>
            <div class="g021-wide"><button type="submit">Fixer le solde d'ouverture</button></div>
        </form>
        @else<p>Aucune saisie autorisée pour ce compte.</p>@endif
    </div>
@else
<div class="g021-grid">
    <article class="g021-card"><span>Solde calculé au {{ now()->format('d/m/Y') }}</span><strong class="g021-value">{{ $montant($bilan['solde']['calcule']) }} Ar</strong><p>Départ : {{ $montant($bilan['solde']['ouverture']) }} Ar au {{ $bilan['solde']['date_ouverture'] }}</p></article>
    <article class="g021-card"><span>Entrées affectées (hors transferts)</span><strong class="g021-value">{{ $montant($bilan['solde']['entrees']) }} Ar</strong><p>Encaissements crédités affectés à ce compte.</p></article>
    <article class="g021-card"><span>Sorties affectées (hors transferts)</span><strong class="g021-value">{{ $montant($bilan['solde']['sorties']) }} Ar</strong><p>Décaissements 021-F actifs affectés à ce compte.</p></article>
    <article class="g021-card"><span>Rapprochement</span><strong class="g021-value">{{ $bilan['rapproches'] }} / {{ $bilan['nombre_releves'] }}</strong><p>{{ $bilan['non_rapproches'] }} ligne(s) de relevé à vérifier.</p></article>
</div>
<p class="g021-info"><strong>Attention :</strong> solde comptable indicatif, pas disponibilité bancaire certifiée. Transferts entrants : {{ $montant($bilan['solde']['transferts_entree']) }} Ar ; sortants : {{ $montant($bilan['solde']['transferts_sortie']) }} Ar. Les relevés ne sont jamais additionnés au livre.</p>
@if($bilan['dernier_releve'])
    <p class="g021-info">Dernier solde de relevé saisi : <strong>{{ $montant($bilan['dernier_releve']->solde_apres) }} Ar</strong> au {{ $bilan['dernier_releve']->date_operation }}.
        Écart indicatif avec le solde calculé à cette date : <strong>{{ $montant($bilan['ecart_indicatif']) }} Ar</strong>. Un solde de relevé à zéro d'écart ne certifie pas à lui seul l'intégralité des opérations.</p>
@endif
<details class="g021-section" open><summary><span>Lignes de relevé et rapprochements</span><small>Consulter, associer ou dissocier les écritures</small></summary>
<div class="g021-body"><div class="g021-table"><table><thead><tr><th>Date</th><th>Référence / libellé</th><th>Sens</th><th>Montant</th><th>Solde relevé</th><th>Rapprochement</th><th>Action</th></tr></thead>
<tbody>@forelse($lignes as $ligne)
<tr><td>{{ $ligne->date_operation }}</td><td>{{ $ligne->reference }}<small>{{ $ligne->libelle }}</small></td>
<td>{{ $ligne->sens==='credit'?'Crédit':'Débit' }}</td><td class="g021-num">{{ $montant($ligne->montant) }}</td>
<td class="g021-num">{{ $ligne->solde_apres===null?'—':$montant($ligne->solde_apres) }}</td>
<td>@if($ligne->statut==='annule') Annulée @elseif($ligne->source_type) Rapprochée : {{ $ligne->source_type }} #{{ $ligne->source_id }} @else À vérifier @endif</td>
<td>@if($peutEcrire && $ligne->statut==='actif')
    @if($ligne->source_type)
    <form method="post" action="{{ route('tresorerie021g.dissocier',[$compte,$ligne->id]) }}">@csrf @method('PATCH')<button class="g021-textbutton" type="submit">Dissocier</button></form>
    @else
    <details class="g021-sub"><summary>Rapprocher</summary>
        <form method="post" action="{{ route('tresorerie021g.rapprocher',[$compte,$ligne->id]) }}">@csrf
            <label>Écriture correspondante<select required name="source_id" id="source-{{ $ligne->id }}" onchange="this.form.elements['source_type'].value=this.selectedOptions[0]?.dataset.type||''">
                <option value="">Choisir…</option>
                @foreach($propositions as $p)@if($p['sens']===$ligne->sens && \App\Services\RapprochementBancaire021G::argent($p['montant'])->isEqualTo(\App\Services\RapprochementBancaire021G::argent($ligne->montant)))
                    <option value="{{ $p['id'] }}" data-type="{{ $p['type'] }}">{{ $p['reference'] }} · {{ $p['date'] }} · {{ $p['type'] }}</option>
                @endif @endforeach
            </select></label><input type="hidden" name="source_type" value=""><button type="submit">Associer</button>
        </form>
    </details>
    <form method="post" action="{{ route('tresorerie021g.ligne.annuler',[$compte,$ligne->id]) }}" onsubmit="return confirm('Annuler cette ligne de relevé ?')">@csrf @method('PATCH')<button class="g021-textbutton" type="submit">Annuler ligne</button></form>
    @endif @endif</td></tr>
@empty<tr><td colspan="7">Aucune ligne de relevé saisie pour ce compte.</td></tr>@endforelse</tbody></table></div>
<div>{{ $lignes->links() }}</div></div></details>
@if($peutEcrire && $c->actif)
<details class="g021-section" @if($errors->any()) open @endif><summary><span>Ajouter une ligne de relevé</span><small>Entrée manuelle depuis la banque ou la caisse</small></summary>
<div class="g021-body"><p class="g021-info">Ligne de relevé = constat externe. Elle ne crée pas d'encaissement ou de décaissement supplémentaire. Vérifier l'exactitude avant validation.</p>
<form class="g021-form" method="post" action="{{ route('tresorerie021g.releve',$compte) }}">@csrf
<label>Date d'opération<input type="date" max="{{ now()->toDateString() }}" name="date_operation" value="{{ old('date_operation') }}" required></label>
<label>Sens<select name="sens" required><option value="credit">Crédit (entrée)</option><option value="debit">Débit (sortie)</option></select></label>
<label>Montant (Ar)<input name="montant" type="number" min="0.01" step="0.01" required></label>
<label>Référence relevé<input name="reference" required maxlength="100"></label>
<label>Libellé relevé<input name="libelle" required maxlength="200"></label>
<label>Solde après opération (facultatif)<input name="solde_apres" type="number" step="0.01"></label>
<div class="g021-wide"><button type="submit">Enregistrer la ligne</button></div>
</form></div></details>
@endif
<details class="g021-section"><summary><span>Opérations non rapprochées</span><small>Suggestions limitées aux écritures affectées à ce compte</small></summary>
<div class="g021-body"><div class="g021-table"><table><thead><tr><th>Type</th><th>Date</th><th>Référence</th><th>Sens</th><th>Montant</th></tr></thead>
<tbody>@forelse($propositions as $p)<tr><td>{{ $p['type'] }}</td><td>{{ $p['date'] }}</td><td>{{ $p['reference'] }}</td><td>{{ $p['sens'] }}</td><td class="g021-num">{{ $montant($p['montant']) }}</td></tr>
@empty<tr><td colspan="5">Aucune écriture à proposer (ou ouverture non renseignée).</td></tr>@endforelse</tbody></table></div></div></details>
@endif
@endsection
