@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021g.css') }}?v=1">
@php
    $montant = static fn ($v) => \App\Support\Montant::afficher((string)$v);
@endphp
<header class="g021-head"><div><p class="g021-eyebrow">FINANCE / RAPPROCHEMENT</p><h1>Trésorerie par compte</h1>
    <p>Soldes calculés, mouvements internes et vérification des relevés bancaires ou de caisse.</p></div>
    <a href="{{ route('tresorerie021f.index') }}">Journal des décaissements</a>
</header>
@if(session('succes')) <p class="g021-success" role="status">{{ session('succes') }}</p> @endif
@if($errors->any()) <div class="g021-error" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div> @endif
<p class="g021-info"><strong>À savoir :</strong> un solde calculé n'est pas un solde bancaire certifié. Il repose sur le solde d'ouverture et les encaissements déclarés « crédités », les décaissements affectés au compte et les virements internes. Les lignes de relevé permettent le rapprochement et ne sont jamais additionnées une seconde fois.</p>
<div class="g021-grid">
    @forelse($comptes as $c)
    @php
        $donnees = $bilan[$c->id];
    @endphp
    <article class="g021-card">
        <div class="g021-top"><span>{{ $c->libelle }}</span><small>{{ ucfirst(str_replace('_',' ',$c->type)) }} @unless($c->actif) · Inactif @endunless</small></div>
        @if($donnees['solde'])
            <strong class="g021-value">{{ $montant($donnees['solde']['calcule']) }} <small>Ar</small></strong>
            <p>Calcul depuis le {{ \Illuminate\Support\Carbon::parse($donnees['solde']['date_ouverture'])->format('d/m/Y') }}</p>
            <div class="g021-meta"><span>{{ $donnees['rapproches'] }} rapprochée(s)</span><span>{{ $donnees['non_rapproches'] }} à vérifier</span></div>
            @if($donnees['ecart_indicatif']!==null)<p>Écart avec dernier solde de relevé : <strong>{{ $montant($donnees['ecart_indicatif']) }} Ar</strong></p>@endif
        @else
            <strong class="g021-value g021-pending">Ouverture à définir</strong>
            <p>Aucun solde calculé avant saisie du montant initial.</p>
        @endif
        <a class="g021-action" href="{{ route('tresorerie021g.compte',$c->id) }}">Consulter le compte</a>
    </article>
    @empty
    <p>Aucun compte bancaire, caisse ou mobile money configuré. Créer un compte depuis la gestion des référentiels avant de définir son solde initial.</p>
    @endforelse
</div>
<details class="g021-section">
    <summary><span>Virements internes</span><small>Déplacer des fonds entre deux comptes sans modifier le total de la société</small></summary>
    <div class="g021-body">
        <p class="g021-info">Un virement est enregistré une fois, sous forme d'une sortie sur le compte source et d'une entrée sur le compte destinataire. Il ne crée ni recette ni dépense nouvelle pour la société.</p>
        <div class="g021-table"><table><thead><tr><th>Date</th><th>Référence</th><th>Source</th><th>Destination</th><th>Montant</th><th>État</th><th></th></tr></thead>
        <tbody>@forelse($virements as $v)
        <tr><td>{{ $v->date_virement }}</td><td>{{ $v->reference }}</td><td>{{ $v->origine }}</td><td>{{ $v->destination }}</td><td class="g021-num">{{ $montant($v->montant) }}</td><td>{{ $v->statut }}</td><td>
            @if($peutEcrire && $v->statut==='actif')<form method="post" action="{{ route('tresorerie021g.virement.annuler',$v->id) }}" onsubmit="return confirm('Annuler ce virement non rapproché ?')">@csrf @method('PATCH')<button class="g021-textbutton" type="submit">Annuler</button></form>@endif
        </td></tr>
        @empty<tr><td colspan="7">Aucun virement enregistré.</td></tr>@endforelse</tbody></table></div>
        @if($peutEcrire)
        <details class="g021-sub"><summary>Enregistrer un virement</summary>
            <form class="g021-form" method="post" action="{{ route('tresorerie021g.virement') }}">@csrf
                <label>Compte source<select name="compte_source_id" required><option value="">Choisir…</option>@foreach($comptes as $c)@if($c->actif && $bilan[$c->id]['solde'])<option value="{{ $c->id }}">{{ $c->libelle }}</option>@endif @endforeach</select></label>
                <label>Compte destination<select name="compte_destination_id" required><option value="">Choisir…</option>@foreach($comptes as $c)@if($c->actif && $bilan[$c->id]['solde'])<option value="{{ $c->id }}">{{ $c->libelle }}</option>@endif @endforeach</select></label>
                <label>Date du virement<input name="date_virement" type="date" required max="{{ now()->toDateString() }}"></label>
                <label>Montant (Ar)<input name="montant" type="number" step="0.01" min="0.01" required></label>
                <label>Référence interne<input name="reference" maxlength="80" required></label>
                <div class="g021-wide"><button type="submit">Enregistrer le virement</button></div>
            </form>
        </details>
        @endif
    </div>
</details>
<details class="g021-section"><summary><span>Comment interpréter les soldes ?</span><small>Contrôles et limites</small></summary>
    <div class="g021-body"><p>Le solde d'ouverture est une référence manuelle fixée à une date. Les mouvements postérieurs à cette date sont intégrés au solde calculé ; les mouvements antérieurs sont exclus, car considérés intégrés dans l'ouverture.</p>
        <p>Les encaissements V2 ne disposent pas d'une date de valeur bancaire spécifique : le calcul utilise leur date enregistrée. Les sorties sans compte affecté sont exclues des soldes par compte.</p>
        <p>La saisie d'une ligne de relevé ne modifie pas le solde calculé. Un rapprochement confirme la correspondance d'une opération déjà saisie ; il ne crée pas de nouveau flux.</p>
        <p>Le rapprochement ligne à ligne est strict : même société, même compte, même sens et même montant. Les opérations partielles ou regroupées feront l'objet d'une extension dédiée, sans rapprochement automatique trompeur.</p>
        <p>Un écart à zéro ne suffit pas à certifier un relevé complet. Cette fonction ne représente pas un compte de résultat ni un bénéfice.</p>
    </div>
</details>
@endsection
