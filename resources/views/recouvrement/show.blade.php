@extends('layouts.app')
@section('content')
<p><a href="{{ route('recouvrement.index') }}">Retour au recouvrement</a></p>
<div class="page-heading">
    <div><h1>{{ $client->nom }}</h1><p class="muted">{{ $client->code }} · Dossier de recouvrement</p></div>
    <div class="heading-actions">
        <a class="button-link" href="{{ route('clients.show', $client) }}">Fiche client</a>
        @if($client->telephone)
            @php($numero = preg_replace('/[^+0-9]/', '', $client->telephone))
            @if($numero)<a class="button-link" href="tel:{{ $numero }}">Appeler</a>@endif
        @endif
    </div>
</div>
<section class="finance-totals" aria-label="Situation de ce client">
    <article><span>Impayé échu</span><strong>{{ \App\Support\Montant::afficher($situation->impaye_echu) }}</strong></article>
    <article><span>En cours</span><strong>{{ \App\Support\Montant::afficher($situation->non_echu) }}</strong></article>
    <article class="total-primary"><span>Total dû</span><strong>{{ \App\Support\Montant::afficher($situation->total_du) }}</strong></article>
    <article><span>0–30 jours</span><strong>{{ \App\Support\Montant::afficher($situation->tranche_0_30) }}</strong></article>
    <article><span>31–60 jours</span><strong>{{ \App\Support\Montant::afficher($situation->tranche_31_60) }}</strong></article>
    <article><span>Plus de 60 jours</span><strong>{{ \App\Support\Montant::afficher($situation->tranche_plus_60) }}</strong></article>
    <article><span>Crédit disponible</span><strong>{{ \App\Support\Montant::afficher($situation->credit_client_disponible) }}</strong></article>
</section>
@if((int) $situation->nb_factures_echues === 0)
    <p class="muted">Aucun impayé échu : les éventuelles factures en cours ne doivent pas déclencher de relance.</p>
@endif
<section class="recouvrement-columns">
    <div>
        <h2>Suivi du dossier</h2>
        @if($peutEcrire)
        <form method="post" action="{{ route('recouvrement.dossier', $client) }}" class="form-panel recouvrement-form">
            @csrf @method('PUT')
            <div class="field"><label for="statut_dossier">Statut du dossier</label>
                <select id="statut_dossier" name="statut_dossier" required>
                    @foreach(['ouvert' => 'Ouvert', 'en_suivi' => 'En suivi', 'promesse' => 'Promesse enregistrée', 'clos' => 'Clos'] as $value => $label)
                        <option value="{{ $value }}" @selected(old('statut_dossier', $dossier?->statut_dossier ?? 'ouvert') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @error('statut_dossier')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <div class="field-grid">
                <div class="field"><label for="promesse_date">Date de promesse</label>
                    <input id="promesse_date" type="date" name="promesse_date" value="{{ old('promesse_date', $dossier?->promesse_date) }}">
                    @error('promesse_date')<span class="field-error">{{ $message }}</span>@enderror
                </div>
                <div class="field"><label for="promesse_montant">Montant promis (Ar)</label>
                    <input id="promesse_montant" type="text" inputmode="decimal" name="promesse_montant" placeholder="100000.00" value="{{ old('promesse_montant', $dossier?->promesse_montant) }}">
                    @error('promesse_montant')<span class="field-error">{{ $message }}</span>@enderror
                </div>
            </div>
            <div class="field"><label for="prochaine_relance">Prochaine relance</label>
                <input id="prochaine_relance" type="date" name="prochaine_relance" value="{{ old('prochaine_relance', $dossier?->prochaine_relance) }}">
                @error('prochaine_relance')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <div class="field"><label for="observations">Observations</label>
                <textarea id="observations" name="observations" rows="3">{{ old('observations', $dossier?->observations) }}</textarea>
                @error('observations')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <button class="primary" type="submit">Enregistrer le suivi</button>
        </form>
        @else
        <div class="detail-panel"><dl class="detail-list">
            <dt>Statut</dt><dd>{{ $dossier?->statut_dossier ?? 'Non renseigné' }}</dd>
            <dt>Promesse</dt><dd>{{ $dossier?->promesse_date ?? '—' }} · {{ $dossier?->promesse_montant ? \App\Support\Montant::afficher($dossier->promesse_montant) : '—' }}</dd>
            <dt>Prochaine relance</dt><dd>{{ $dossier?->prochaine_relance ?? '—' }}</dd>
            <dt>Observations</dt><dd class="pre-wrap">{{ $dossier?->observations ?? '—' }}</dd>
        </dl></div>
        @endif
    </div>
    <div>
        <h2>Nouvelle action</h2>
        @if($peutEcrire)
        <form method="post" action="{{ route('recouvrement.actions.store', $client) }}" class="form-panel recouvrement-form">
            @csrf
            <div class="field"><label for="date_action">Date de l'action</label>
                <input id="date_action" type="date" name="date_action" value="{{ old('date_action', $dateDuJour) }}" required>
                @error('date_action')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <div class="field"><label for="canal">Canal</label><select id="canal" name="canal">
                <option value="">Non précisé</option>
                @foreach(['telephone' => 'Téléphone', 'whatsapp' => 'WhatsApp', 'email' => 'E-mail', 'visite' => 'Visite', 'courrier' => 'Courrier', 'autre' => 'Autre'] as $value => $label)
                    <option value="{{ $value }}" @selected(old('canal') === $value)>{{ $label }}</option>
                @endforeach
            </select>@error('canal')<span class="field-error">{{ $message }}</span>@enderror</div>
            <div class="field"><label for="commentaire">Compte rendu de l'action</label>
                <textarea id="commentaire" name="commentaire" rows="5" required maxlength="10000">{{ old('commentaire') }}</textarea>
                @error('commentaire')<span class="field-error">{{ $message }}</span>@enderror
            </div>
            <button class="primary" type="submit">Ajouter à l'historique</button>
        </form>
        @else<p class="muted">Votre rôle ne permet pas de saisir des actions.</p>@endif
    </div>
</section>
<h2>Factures avec reste à payer</h2>
<div class="table-scroll"><table><thead><tr><th>Numéro</th><th>Date</th><th>Échéance</th><th>Statut</th><th class="money">Reste net</th></tr></thead><tbody>
@forelse($factures as $facture)
<tr><td><a href="{{ route('factures.show', $facture->id) }}">{{ $facture->numero }}</a></td>
<td>{{ $facture->date_facture }}</td><td>{{ $facture->echeance }}</td>
<td><span class="status status-{{ $facture->statut }}">{{ \App\Support\StatutComptable::facture($facture->statut) }}</span></td>
<td class="money">{{ \App\Support\Montant::afficher($facture->reste_net) }}</td></tr>
@empty<tr><td colspan="5">Aucune facture avec reste à payer.</td></tr>@endforelse
</tbody></table></div>
<h2>Historique des actions</h2>
<div class="table-scroll"><table><thead><tr><th>Date</th><th>Canal</th><th>Commentaire</th><th>Auteur</th></tr></thead><tbody>
@forelse($actions as $action)<tr><td>{{ $action->date_action }}</td><td>{{ $action->canal ?: '—' }}</td><td class="pre-wrap">{{ $action->commentaire }}</td><td>{{ $action->auteur ?? 'Non renseigné' }}</td></tr>
@empty<tr><td colspan="4">Aucune action enregistrée.</td></tr>@endforelse
</tbody></table></div>
<div class="pagination-block">{{ $actions->links() }}</div>
@endsection
