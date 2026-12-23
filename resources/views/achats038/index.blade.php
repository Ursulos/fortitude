@extends('layouts.app')
@section('title', 'Demandes d’achat')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php
    $mga = fn ($x) => number_format((float) $x, 0, ',', ' ').' MGA';
    $date = fn ($x) => $x ? \Illuminate\Support\Carbon::parse($x)->format('d/m/Y') : '—';
@endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Demandes d’achat</h1>
        <p class="x28-actions">@if($peutDemander)<a class="x28-bouton" href="{{ route('achats.create') }}" style="font-size:1.1em;padding:.6em 1.2em">+ Nouvelle demande</a>@endif
            @if($peutValider)<a class="x28-bouton" href="{{ route('achats.reglages') }}">Réglages</a>@endif</p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if($peutDemander && (float) $seuil > 0)<p class="x28-note">Les demandes jusqu’à {{ $mga($seuil) }} sont approuvées automatiquement.</p>@endif

    <section class="x28-panel"><div class="x28-kpis">
        @if($peutValider)<div><span>À valider</span><strong class="{{ $resume['a_valider'] > 0 ? 'x30-alerte' : '' }}">{{ $resume['a_valider'] }}</strong></div>@endif
        <div><span>{{ $voirTout ? 'Autorisées, pas encore achetées' : 'À acheter (autorisées)' }}</span><strong class="{{ $resume['a_acheter'] > 0 ? 'x30-note-alerte' : '' }}">{{ $resume['a_acheter'] }}</strong></div>
        @if($peutVerifier)<div><span>Justificatifs à vérifier</span><strong class="{{ $resume['a_verifier'] > 0 ? 'x30-note-alerte' : '' }}">{{ $resume['a_verifier'] }}</strong></div>@endif
        @if($voirTout)<div><span>Dépenses du mois</span><strong>{{ $mga($resume['depenses_mois']) }}</strong></div>
        <div><span>Dépassements du mois</span><strong class="{{ $resume['depassements'] > 0 ? 'x30-alerte' : '' }}">{{ $resume['depassements'] }}</strong></div>@endif
    </div></section>

    @if($peutValider && $aValider->isNotEmpty())
    <section class="x28-panel"><h2>À valider ({{ $aValider->count() }})</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Demande</th><th>Montant demandé</th><th>Décision</th></tr></thead>
            <tbody>
            @foreach($aValider as $d)
                <tr>
                    <td><strong>{{ $d->objet }}</strong>@if($d->urgence === 'urgente') <span class="x30-alerte">URGENT</span>@endif<br><small>{{ $d->numero }} · {{ $d->demandeur_nom }}@if($d->agence_nom) · {{ $d->agence_nom }}@endif · {{ $categories[$d->categorie] }}@if($d->fournisseur) · {{ $d->fournisseur }}@endif</small>@if($d->justification)<br><small>{{ $d->justification }}</small>@endif</td>
                    <td><strong>{{ $mga($d->montant_estime) }}</strong></td>
                    <td class="x28-actions">
                        <form method="POST" action="{{ route('achats.approuver', $d->id) }}" class="x28-inline">@csrf
                            <input type="text" name="montant_autorise" inputmode="decimal" value="{{ (int) $d->montant_estime == (float) $d->montant_estime ? (int) $d->montant_estime : $d->montant_estime }}" aria-label="Montant autorisé" style="width:8em">
                            <button type="submit" class="x28-bouton">Approuver</button></form>
                        <form method="POST" action="{{ route('achats.refuser', $d->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_decision" minlength="3" maxlength="300" placeholder="motif du refus" aria-label="Motif du refus" required>
                            <button type="submit">Refuser</button></form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </section>
    @endif

    <section class="x28-panel">
        <h2>{{ $voirTout ? 'Toutes les demandes' : 'Mes demandes' }}</h2>
        @if($voirTout)
        <form method="GET" action="{{ route('achats.index') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Agence<select name="agence_id"><option value="">Toutes</option>@foreach($agences as $a)<option value="{{ $a->id }}" @selected((int) ($filtres['agence_id'] ?? 0) === (int) $a->id)>{{ $a->nom }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label><label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        @endif
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Demande</th><th>Montants</th><th>État</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($demandes as $d)
                @php $expiree = $d->statut === 'approuvee' && (string) $d->valide_jusqu_au < $aujourdhui; $miens = (int) $d->demandeur_id === (int) auth()->id(); @endphp
                <tr>
                    <td><strong>{{ $d->objet }}</strong>@if($d->urgence === 'urgente') <span class="x30-alerte">URGENT</span>@endif<br><small>{{ $d->numero }} · {{ $date($d->created_at) }}@if($voirTout) · {{ $d->demandeur_nom }}@endif @if($d->agence_nom) · {{ $d->agence_nom }}@endif</small></td>
                    <td>Demandé : {{ $mga($d->montant_estime) }}@if($d->montant_autorise)<br>Autorisé : <strong>{{ $mga($d->montant_autorise) }}</strong>@if($d->auto_approuvee) <small>(automatique)</small>@endif @endif
                        @if($d->montant_reel)<br>Payé : {{ $mga($d->montant_reel) }}@if($d->depassement) <span class="x30-alerte">dépassement</span>@endif @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$d->statut] }}</span>@if($d->statut === 'approuvee')<br><small class="{{ $expiree ? 'x30-alerte' : '' }}">{{ $expiree ? 'Autorisation expirée' : 'Valable jusqu’au '.$date($d->valide_jusqu_au) }}</small>@endif
                        @if($d->motif_decision)<br><small>{{ $d->motif_decision }}</small>@endif @if($d->decideur_nom && in_array($d->statut, ['approuvee', 'refusee'], true))<br><small>par {{ $d->decideur_nom }}</small>@endif
                        @if($d->reference_piece)<br><small>Pièce : {{ $d->reference_piece }}</small>@endif</td>
                    <td class="x28-actions">
                        @if($d->statut === 'demandee' && $miens)
                            <form method="POST" action="{{ route('achats.annuler', $d->id) }}" class="x28-inline">@csrf<button type="submit">Annuler ma demande</button></form>
                        @endif
                        @if($d->statut === 'approuvee' && $miens && ! $expiree)
                            <form method="POST" action="{{ route('achats.acheter', $d->id) }}" class="x28-bloc">@csrf
                                <label>Montant payé (MGA)<input type="text" name="montant_reel" inputmode="decimal" value="{{ (int) $d->montant_autorise == (float) $d->montant_autorise ? (int) $d->montant_autorise : $d->montant_autorise }}" required></label>
                                <label>N° facture ou reçu<input type="text" name="reference_piece" minlength="3" maxlength="100" required></label>
                                <button type="submit" class="x28-bouton">J’ai acheté</button></form>
                        @endif
                        @if($d->statut === 'approuvee' && $peutValider)
                            <form method="POST" action="{{ route('achats.annuler', $d->id) }}" class="x28-inline">@csrf
                                <input type="text" name="motif_decision" minlength="3" maxlength="300" placeholder="motif" aria-label="Motif" required><button type="submit">Retirer l’autorisation</button></form>
                        @endif
                        @if($d->statut === 'achetee' && $peutVerifier && (! $d->depassement || $peutValider))
                            <form method="POST" action="{{ route('achats.verifier', $d->id) }}" class="x28-inline">@csrf<button type="submit" class="x28-bouton">Justificatif vérifié</button></form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">Aucune demande.@if($peutDemander) Cliquez sur « Nouvelle demande » pour en faire une.@endif</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $demandes->links() }}
    </section>
</main>
@endsection
