@extends('layouts.app')
@section('title', 'Devis '.$devis->numero)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); @endphp
<main class="d25-page">
    <div class="d25-entete">
        <h1>Devis {{ $devis->numero }} @if($devis->revision > 1)<small>(révision {{ $devis->revision }})</small>@endif</h1>
        <span class="d25-statut d25-statut-{{ $statutEffectif }}">{{ \App\Models\DevisCommercial025::LIBELLES[$statutEffectif] ?? $statutEffectif }}</span>
    </div>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="d25-panel">
        <dl class="d25-dl">
            <dt>Objet</dt><dd>{{ $devis->objet }}</dd>
            <dt>Destinataire</dt><dd>{{ $devis->client_nom ?? $devis->prospect_nom ?? '—' }}</dd>
            <dt>Commercial</dt><dd>{{ $commercialNom ?? 'Non attribué' }}</dd>
            <dt>Date / validité</dt><dd>{{ $devis->date_devis }} → {{ $devis->date_validite }}</dd>
            @if($devis->date_envoi)<dt>Envoyé le</dt><dd>{{ $devis->date_envoi }}</dd>@endif
            @if($devis->statut === 'accepte')<dt>Accepté</dt><dd>le {{ $devis->date_decision }} par {{ $devis->signataire_client }}@if($devis->reference_bon_commande) — bon de commande {{ $devis->reference_bon_commande }}@endif</dd>@endif
            @if(in_array($devis->statut, ['refuse', 'annule'], true))<dt>{{ $devis->statut === 'refuse' ? 'Refusé' : 'Annulé' }}</dt><dd>le {{ $devis->date_decision }} — {{ $devis->motif_decision }}</dd>@endif
            @if($opportunite)<dt>Opportunité</dt><dd><a href="{{ route('commercial.opportunites.show', $opportunite->id) }}">{{ $opportunite->titre }}</a> ({{ $opportunite->etape }})</dd>@endif
            @if($parent)<dt>Révision de</dt><dd><a href="{{ route('commercial.devis.show', $parent->id) }}">{{ $parent->numero }}</a></dd>@endif
            @if($contrat)<dt>Contrat</dt><dd><a href="{{ route('contrats.show', $contrat->id) }}">{{ $contrat->reference }}</a> ({{ $contrat->statut }})</dd>@endif
        </dl>
    </section>

    <section class="d25-panel">
        <h2>Lignes</h2>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Désignation</th><th>Fréquence</th><th>Qté</th><th>Prix unitaire HT</th><th>Remise</th><th>TVA</th><th>Total HT</th></tr></thead>
            <tbody>
            @foreach($lignes as $l)
                <tr><td>{{ $l['ordre'] }}</td><td>{{ $l['designation'] }}</td><td>{{ $l['frequence'] }}</td><td>{{ $l['quantite'] }}</td>
                    <td>{{ $m($l['prix_unitaire_ht']) }}</td><td>{{ $l['remise_pourcent'] }} %</td>
                    <td>{{ rtrim(rtrim(number_format((float) $l['tva_taux'] * 100, 2, '.', ''), '0'), '.') }} %</td><td>{{ $m($l['total_ht']) }}</td></tr>
            @endforeach
            </tbody>
            <tfoot>
                <tr><th colspan="7">Total HT</th><th>{{ $m($devis->total_ht) }}</th></tr>
                <tr><th colspan="7">TVA</th><th>{{ $m($devis->total_tva) }}</th></tr>
                <tr><th colspan="7">Total TTC</th><th>{{ $m($devis->total_ttc) }}</th></tr>
            </tfoot>
        </table></div>
        @if($devis->conditions)<h3>Conditions</h3><p class="d25-pre">{{ $devis->conditions }}</p>@endif
    </section>

    @if($devis->statut === 'accepte' && \Brick\Math\BigDecimal::of($facturation['ponctuel']['ht'])->isGreaterThan(0))
    <section class="d25-panel">
        <h2>Facturation des lignes ponctuelles</h2>
        @if(count($tranches) > 0)
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>#</th><th>Nature</th><th>Facture</th><th>Date</th><th>HT</th><th>TVA</th></tr></thead>
            <tbody>
            @foreach($tranches as $t)
                <tr><td>{{ $t->rang }}</td><td>{{ ['acompte' => 'Acompte', 'intermediaire' => 'Intermédiaire', 'solde' => count($tranches) === 1 ? 'Facture complète' : 'Solde'][$t->nature] }}</td>
                    <td><a href="{{ route('factures.show', $t->facture_id) }}">facture {{ $t->numero }}</a></td><td>{{ $t->date_facture }}</td>
                    <td>{{ $m($t->montant_ht) }}</td><td>{{ $m($t->montant_tva) }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
        @if(\Brick\Math\BigDecimal::of($situation['reste_ht'])->isGreaterThan(0))
            <p>Reste à facturer : <strong>{{ $m($situation['reste_ht']) }} HT</strong> sur {{ $m($situation['total_ht']) }} HT (déjà facturé {{ $m($situation['facture_ht']) }}).
            @if($peutFacturer)<a class="d25-bouton" href="{{ route('factures.devis.create', $devis->id) }}">{{ count($tranches) === 0 ? 'Créer la facture' : 'Facturer la suite' }}</a>@else Transmettre à la comptabilité pour facturation.@endif</p>
        @else
            <p>Entièrement facturé.</p>
        @endif
    </section>
    @endif

    @if(count($relances) > 0 || ($peutEcrire && $devis->statut === 'envoye'))
    <section class="d25-panel">
        <h2>Relances</h2>
        @if(count($relances) > 0)
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Date</th><th>Canal</th><th>Note</th><th>Prochaine relance</th><th>Par</th></tr></thead>
            <tbody>
            @foreach($relances as $r)
                <tr><td>{{ $r->date_relance }}</td><td>{{ $canaux[$r->canal] ?? $r->canal }}</td><td>{{ $r->note }}</td><td>{{ $r->prochaine_relance ?? '—' }}</td><td>{{ $r->auteur }}</td></tr>
            @endforeach
            </tbody>
        </table></div>
        @endif
        @if($peutEcrire && $devis->statut === 'envoye')
        <form method="POST" action="{{ route('commercial.devis.relancer', $devis->id) }}" class="d25-bloc">@csrf
            <h3>Enregistrer une relance</h3>
            <label>Date<input type="date" name="date_relance" value="{{ old('date_relance', now()->toDateString()) }}" max="{{ now()->toDateString() }}" required></label>
            <label>Canal<select name="canal">@foreach($canaux as $code => $libelle)<option value="{{ $code }}" @selected(old('canal') === $code)>{{ $libelle }}</option>@endforeach</select></label>
            <label>Ce qui a été dit ou convenu<input type="text" name="note" minlength="3" maxlength="500" value="{{ old('note') }}" required></label>
            <label>Prochaine relance (facultatif)<input type="date" name="prochaine_relance" value="{{ old('prochaine_relance') }}"></label>
            <button type="submit">Enregistrer</button>
        </form>
        @endif
    </section>
    @endif

    <section class="d25-panel">
        <h2>Actions</h2>
        <p class="d25-actions"><a class="d25-bouton" href="{{ route('commercial.devis.imprimer', $devis->id) }}" target="_blank" rel="noopener">Imprimer / PDF</a>
        @if($peutEcrire && $devis->statut === 'brouillon')
            <a class="d25-bouton" href="{{ route('commercial.devis.edit', $devis->id) }}">Modifier</a>
        @endif</p>

        @if($peutEcrire)
        @if($devis->statut === 'brouillon')
            <form method="POST" action="{{ route('commercial.devis.envoyer', $devis->id) }}" class="d25-inline">@csrf<button type="submit">Marquer comme envoyé au client</button></form>
        @endif

        @if($devis->statut === 'envoye')
            <form method="POST" action="{{ route('commercial.devis.accepter', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Enregistrer l’acceptation (signature)</h3>
                <label>Date d’acceptation<input type="date" name="date_decision" value="{{ old('date_decision', now()->toDateString()) }}" required></label>
                <label>Signataire côté client<input type="text" name="signataire_client" maxlength="150" value="{{ old('signataire_client') }}" required></label>
                <label>Bon de commande (facultatif)<input type="text" name="reference_bon_commande" maxlength="60" value="{{ old('reference_bon_commande') }}"></label>
                <button type="submit">Accepter le devis</button>
            </form>
            <form method="POST" action="{{ route('commercial.devis.refuser', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Enregistrer un refus</h3>
                <label>Motif<input type="text" name="motif" minlength="5" maxlength="200" required></label>
                @if($opportunite)<label class="d25-case"><input type="checkbox" name="opportunite_perdue" value="1"> Marquer aussi l’opportunité comme perdue</label>@endif
                <button type="submit">Refuser</button>
            </form>
        @endif

        @if(in_array($devis->statut, ['brouillon', 'envoye'], true))
            <form method="POST" action="{{ route('commercial.devis.annuler', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Annuler le devis</h3>
                <label>Motif<input type="text" name="motif" minlength="5" maxlength="200" required></label>
                <button type="submit">Annuler</button>
            </form>
        @endif

        <form method="POST" action="{{ route('commercial.devis.dupliquer', $devis->id) }}" class="d25-inline">@csrf
            <button type="submit">Créer une révision (copie en brouillon)</button></form>

        <form method="POST" action="{{ route('commercial.devis.attribuer', $devis->id) }}" class="d25-bloc">@csrf
            <h3>Commercial en charge</h3>
            <label>Commercial
                <select name="commercial_id"><option value="">Non attribué</option>
                    @foreach($commerciaux as $c)<option value="{{ $c->id }}" @selected((int) $devis->commercial_id === (int) $c->id)>{{ $c->nom }}</option>@endforeach
                </select></label>
            <button type="submit">Enregistrer</button>
        </form>

        @if($devis->statut === 'accepte' && $devis->contrat_id === null)
            @if(! $recurrent)
                <p class="d25-note">Ce devis ne contient que des lignes ponctuelles : il n’y a pas de contrat à créer. Facturez directement ({{ $m($ponctuel) }} HT).</p>
            @elseif($peutConvertir)
            <form method="POST" action="{{ route('commercial.devis.convertir', $devis->id) }}" class="d25-bloc">@csrf
                <h3>Convertir en contrat</h3>
                <label>Périodicité de facturation
                    <select name="periodicite">
                        @foreach($apercu as $p => $montant)<option value="{{ $p }}" @selected(old('periodicite', $periodiciteSuggeree) === $p)>{{ $p }} — {{ $m($montant) }} HT par période</option>@endforeach
                    </select></label>
                <label>Début du contrat<input type="date" name="date_debut" value="{{ old('date_debut', now()->toDateString()) }}" required></label>
                <label>Fin (facultatif)<input type="date" name="date_fin" value="{{ old('date_fin') }}"></label>
                <label>Référence du contrat<input type="text" name="reference" maxlength="60" value="{{ old('reference', 'CTR-'.substr($devis->numero, 4)) }}"></label>
                @if($devis->client_id === null)
                    <label>Client existant
                        <select name="client_id"><option value="">—</option>
                            @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) old('client_id') === (int) $c->id)>{{ $c->nom }} ({{ $c->code }})</option>@endforeach
                        </select></label>
                    @if($peutCreerClient)
                        <label class="d25-case"><input type="checkbox" name="creer_client" value="1" @checked(old('creer_client'))> Ou créer le client à partir du prospect</label>
                        <label>Code du nouveau client<input type="text" name="client_code" maxlength="20" value="{{ old('client_code') }}"></label>
                        <label>Nom du client<input type="text" name="client_nom" maxlength="200" value="{{ old('client_nom', $prospect?->nom) }}"></label>
                    @else
                        <p class="d25-note">La création d’un client est réservée à la direction : choisissez un client existant ou demandez sa création.</p>
                    @endif
                @endif
                @if(\Brick\Math\BigDecimal::of($ponctuel)->isGreaterThan(0))<p class="d25-note">Les lignes ponctuelles ({{ $m($ponctuel) }} HT) ne sont pas incluses dans le contrat ; elles seront mentionnées dans ses notes.</p>@endif
                <button type="submit">Créer le contrat (brouillon)</button>
            </form>
            @else
                <p class="d25-note">La conversion en contrat requiert les droits d’écriture sur le module Contrats ; demandez à la direction de la société.</p>
            @endif
        @endif
        @endif
    </section>
</main>
@endsection
