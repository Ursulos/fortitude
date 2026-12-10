@extends('layouts.app')
@section('content')
@php
    $risques = ['a_jour' => 'À jour', 'credit_client' => 'Crédit client', 'faible' => 'Faible', 'moyen' => 'Moyen', 'eleve' => 'Élevé', 'critique' => 'Critique'];
@endphp
<div class="page-heading">
    <div>
        <h1>Recouvrement</h1>
        <p class="muted">Situation clients · Montants en Ariary · Toutes années</p>
    </div>
    <div class="heading-actions">
        <a class="button-link" href="{{ route('recouvrement.rapport') }}">Compte rendu journalier</a>
    </div>
</div>
<section class="finance-totals" aria-label="Synthèse recouvrement">
    <article><span>Impayés échus</span><strong>{{ \App\Support\Montant::afficher($totaux->echu ?? '0') }}</strong></article>
    <article><span>Factures en cours</span><strong>{{ \App\Support\Montant::afficher($totaux->non_echu ?? '0') }}</strong></article>
    <article class="total-primary"><span>Total dû</span><strong>{{ \App\Support\Montant::afficher($totaux->total_du ?? '0') }}</strong></article>
    <article><span>Crédit client disponible</span><strong>{{ \App\Support\Montant::afficher($totaux->credit ?? '0') }}</strong></article>
    <article><span>Relances à faire</span><strong>{{ $relances }}</strong><small>Sur impayés échus uniquement</small></article>
    <article><span>Promesses dépassées</span><strong>{{ $promesses }}</strong><small>Date de promesse passée et impayé échu</small></article>
</section>
<form method="get" class="finance-filters" aria-label="Filtrer les dossiers">
    <div class="field"><label for="q">Client</label><input id="q" name="q" value="{{ $q }}" placeholder="Nom ou code"></div>
    <div class="field"><label for="agence_id">Agence</label><select id="agence_id" name="agence_id"><option value="">Toutes</option>
        @foreach($agences as $agence)<option value="{{ $agence->id }}" @selected($agenceId === (int) $agence->id)>{{ $agence->nom ?: $agence->code }}</option>@endforeach
    </select></div>
    <div class="field"><label for="risque">Niveau de risque</label><select id="risque" name="risque"><option value="">Tous</option>
        @foreach($risques as $code => $libelle)<option value="{{ $code }}" @selected($risque === $code)>{{ $libelle }}</option>@endforeach
    </select></div>
    <div class="field"><label for="tranche">Tranche</label><select id="tranche" name="tranche"><option value="">Toutes</option>
        <option value="0_30" @selected($tranche === '0_30')>0–30 jours</option>
        <option value="31_60" @selected($tranche === '31_60')>31–60 jours</option>
        <option value="plus_60" @selected($tranche === 'plus_60')>Plus de 60 jours</option>
        <option value="non_echu" @selected($tranche === 'non_echu')>Non échu</option>
    </select></div>
    <div class="field"><label for="suivi">Actions à suivre</label><select id="suivi" name="suivi">
        <option value="tous" @selected($suivi === 'tous')>Toutes</option>
        <option value="relance" @selected($suivi === 'relance')>Relances à faire</option>
        <option value="promesse" @selected($suivi === 'promesse')>Promesses dépassées</option>
    </select></div>
    <button type="submit">Filtrer</button><a href="{{ route('recouvrement.index') }}">Effacer</a>
</form>
<div class="table-scroll recouvrement-table"><table>
    <thead><tr><th>Client</th><th>Risque</th><th class="money">Échu</th><th class="money">En cours</th><th class="money">Total dû</th><th>Prochaine relance</th><th>Dernière action</th><th></th></tr></thead>
    <tbody>
    @forelse($lignes as $ligne)
    <tr>
        <td><a href="{{ route('recouvrement.show', $ligne->client_id) }}"><strong>{{ $ligne->nom }}</strong></a><div class="muted">{{ $ligne->code }}</div></td>
        <td><span class="status status-risque-{{ $ligne->niveau_risque }}">{{ $risques[$ligne->niveau_risque] ?? $ligne->niveau_risque }}</span></td>
        <td class="money">{{ \App\Support\Montant::afficher($ligne->impaye_echu) }}</td>
        <td class="money">{{ \App\Support\Montant::afficher($ligne->non_echu) }}</td>
        <td class="money"><strong>{{ \App\Support\Montant::afficher($ligne->total_du) }}</strong></td>
        <td>
            {{ $ligne->prochaine_relance ? \Carbon\Carbon::parse($ligne->prochaine_relance)->format('d/m/Y') : '—' }}
            @if($ligne->prochaine_relance && $ligne->prochaine_relance <= $aujourdhui && $ligne->impaye_echu > 0)
                <span class="status status-en_retard">À faire</span>
            @endif
        </td>
        <td>
            @if($ligne->derniere_action_date)
                <span class="muted">{{ \Carbon\Carbon::parse($ligne->derniere_action_date)->format('d/m/Y') }}</span>
                <div class="comment-preview">{{ $ligne->dernier_commentaire }}</div>
            @else — @endif
        </td>
        <td><a href="{{ route('recouvrement.show', $ligne->client_id) }}">Voir</a></td>
    </tr>
    @empty<tr><td colspan="8">Aucun dossier ne correspond aux filtres.</td></tr>@endforelse
    </tbody>
</table></div>
<div class="pagination-block">{{ $lignes->links() }}</div>
<p class="muted">Les relances et les risques sont calculés sur les impayés échus. Une facture en cours ne déclenche pas de relance.</p>
@endsection
