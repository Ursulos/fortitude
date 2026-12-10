@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021j.css') }}?v=1">
@php
    $fmt = static fn($v) => number_format((float)($v ?? 0), 2, ',', ' ');
@endphp
<main class="re21">
    <header class="re21-heading"><div><p class="re21-subtitle">DOSSIER DE RÉSILIATION</p><h1>{{ $r->reference_demande }}</h1>
        <p>{{ $client->nom ?? 'Client' }} · {{ $contrat->reference ?? 'Contrat' }} · {{ $r->nature }} · {{ $r->statut }}</p></div>
        <a href="{{ route('resiliations021j.index') }}">Tous les dossiers</a></header>
    @if(session('succes'))<p class="re21-notice" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="re21-alert" role="alert"><strong>Vérifier les informations</strong><ul>@foreach($errors->all() as $err)<li>{{ $err }}</li>@endforeach</ul></div>@endif
    <div class="re21-kpis">
        <article><span>Prise d'effet</span><strong>{{ $r->date_effet }}</strong></article>
        <article><span>État du contrat</span><strong>{{ $contrat->statut ?? '—' }}</strong></article>
        <article><span>Matériel à récupérer</span><strong>{{ $fmt($parc['reste']) }}</strong></article>
        <article><span>Solde client à suivre (MGA)</span><strong>{{ $fmt($impayes->total_du ?? 0) }}</strong></article>
    </div>
    <section class="re21-card"><h2>Contexte et décision</h2>
        <p><strong>Motif :</strong> {{ $r->motif }}</p>
        <p><strong>Référence :</strong> {{ $r->reference_demande }} · <strong>Site :</strong> {{ $r->site_client_id ?? 'Tous les sites du client' }}</p>
        @if($r->observations)<p>{{ $r->observations }}</p>@endif
        <p class="re21-muted">Une demande future ne prend effet qu'après validation à la date prévue. Aucune facture ni aucun impayé ne sont supprimés.</p>
        @if($r->statut==='demande' && $droits['valider'])
            <div class="re21-actions"><form method="post" action="{{ route('resiliations021j.valider',$r->id) }}">@csrf @method('PATCH')<button type="submit">Valider la prise d'effet</button></form>
            <form method="post" action="{{ route('resiliations021j.annuler',$r->id) }}">@csrf @method('PATCH')<button class="re21-secondary" type="submit">Annuler la demande</button></form></div>
        @endif
    </section>
    <details class="re21-card" open><summary>Matériel chez le client et restitutions <small>{{ count($parc['lignes']) }} référence(s) / série(s)</small></summary>
        <div class="re21-table"><table><thead><tr><th>Matériel</th><th>Site</th><th>Série</th><th>Attendu</th><th>Reçu</th><th>Restant</th></tr></thead><tbody>
        @forelse($parc['lignes'] as $l)<tr><td>{{ $l->article_reference }} — {{ $l->article_nom }}</td><td>{{ $l->site_client_id ?? 'Sans site' }}</td>
            <td>{{ $l->numero_serie ?? '—' }}</td><td>{{ $fmt($l->quantite_attendue) }}</td><td>{{ $fmt($l->quantite_revenue) }}</td><td>{{ $fmt($l->quantite_restante) }}</td></tr>
        @empty<tr><td colspan="6">@if($r->statut==='demande')Le relevé du matériel sera effectué à la validation.@else Aucun matériel à récupérer pour ce dossier. @endif</td></tr>@endforelse
        </tbody></table></div>
        @if($r->statut==='validee' && $r->nature!=='suspension' && $droits['restituer'])
            <details class="re21-inside"><summary>Enregistrer une restitution physique <small>Avec bon et contrôle d'état</small></summary>
                @foreach($parc['lignes'] as $l)
                    @if((float)$l->quantite_restante > 0)
                    <form method="post" class="re21-return" action="{{ route('resiliations021j.restituer', [$r->id,$l->id]) }}">@csrf
                        <input type="hidden" name="operation_uuid_021i" value="{{ (string)\Illuminate\Support\Str::uuid() }}">
                        <strong>{{ $l->article_reference }} {{ $l->numero_serie ? '· '.$l->numero_serie : '' }} — reste {{ $fmt($l->quantite_restante) }}</strong>
                        <label>Date <input type="date" name="date_mouvement" max="{{ now()->toDateString() }}" value="{{ now()->toDateString() }}" required></label>
                        <label>Quantité <input type="number" name="quantite" min="0.01" max="{{ $l->quantite_restante }}" step="0.01" value="{{ $l->numero_serie ? '1' : $l->quantite_restante }}" required></label>
                        <label>Bon de retour <input name="reference_document" maxlength="80" required></label>
                        <label>Observation <input name="observations" maxlength="2000"></label>
                        <label class="re21-check"><input type="checkbox" name="controle_qualite" value="1" required>Matériel physiquement reçu et contrôlé comme réutilisable avant remise au dépôt</label>
                        <button type="submit">Confirmer le retour</button>
                    </form>
                    @endif
                @endforeach
            </details>
        @endif
        <p class="re21-muted">Les retours ne modifient le dépôt qu'après constat physique. Un matériel défectueux ne doit pas être réintroduit comme disponible : traitement SAV / quarantaine séparé à prévoir.</p>
        <p><a href="{{ route('stock021i.client',$r->client_id) }}">Voir l'historique complet du matériel chez ce client</a></p>
    </details>
    <details class="re21-card"><summary>Échéances et recouvrement <small>Vérification humaine requise</small></summary>
        <div class="re21-table"><table><thead><tr><th>Période</th><th>Montant HT prévisionnel</th><th>Statut</th><th>Bloquée</th></tr></thead><tbody>
        @forelse($echeances as $e)<tr><td>{{ $e->date_debut_periode }} → {{ $e->date_fin_periode }}</td><td>{{ $fmt($e->montant_ht_previsionnel) }}</td>
            <td>{{ $e->statut }}</td><td>{{ $e->bloquee_021j ? 'À contrôler' : 'Non' }}</td></tr>
        @empty<tr><td colspan="4">Aucune échéance prévue.</td></tr>@endforelse
        </tbody></table></div>
        <p class="re21-muted">Les périodes chevauchant la résiliation sont signalées sans suppression. Les factures émises ne sont jamais modifiées automatiquement. Le moteur de facturation indépendant doit encore appliquer ces blocages avant toute automatisation.</p>
        <p><strong>Impayés échus :</strong> {{ $fmt($impayes->impaye_echu ?? 0) }} MGA · <strong>Non échus :</strong> {{ $fmt($impayes->non_echu ?? 0) }} MGA.</p>
        <a href="{{ route('recouvrement.show',$r->client_id) }}">Consulter le recouvrement du client</a>
    </details>
    @if($r->statut==='validee' && $droits['valider'])
        <details class="re21-card"><summary>Clôturer le dossier <small>Seulement après retour intégral et vérification financière</small></summary>
            <div class="re21-pad"><p>La clôture ne signifie pas que les créances sont réglées. Vérifiez les factures, pénalités éventuelles et échéances sans les supprimer.</p>
                <form method="post" action="{{ route('resiliations021j.cloturer',$r->id) }}">@csrf @method('PATCH')
                    <label class="re21-check"><input type="checkbox" name="verification_financiere" value="1" required>J'ai contrôlé manuellement les créances et les échéances du client.</label>
                    <button type="submit" @disabled((float)$parc['reste'] > 0)>Clôturer le dossier</button>
                </form>
            </div>
        </details>
    @endif
</main>
@endsection
