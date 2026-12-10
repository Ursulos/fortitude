@extends('layouts.app')
@section('title', 'Devis à relancer')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude025.css') }}">
@php $m = fn ($v) => \App\Support\Montant::afficher($v); $aujourdhui = now()->toDateString(); @endphp
<main class="d25-page">
    <div class="d25-entete"><h1>Devis à relancer</h1><a class="d25-bouton" href="{{ route('commercial.devis.index') }}">Tous les devis</a></div>
    <p class="d25-note">Liste calculée automatiquement : devis envoyés sans réponse depuis 5 jours, dont la validité approche (7 jours) ou vient d’expirer (moins de 30 jours), et relances dont la date prévue est atteinte. Après une relance, le devis réapparaît à la date choisie, ou 3 jours plus tard par défaut.</p>
    @if(session('succes'))<p role="status" class="d25-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="d25-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="d25-kpis">
        <div><span>À relancer</span><strong>{{ $comptes['a_relancer'] }}</strong></div>
        <div><span>À clôturer</span><strong>{{ $comptes['a_cloturer'] }}</strong><small>envoyés, expirés depuis plus de 30 jours : à marquer refusés ou annulés</small></div>
    </section>
    <section class="d25-panel">
        <p class="d25-actions">
            <a class="d25-bouton" href="{{ route('commercial.devis.relances') }}">Tous</a>
            @foreach($categories as $code => $libelle)<a class="d25-bouton" href="{{ route('commercial.devis.relances', ['categorie' => $code]) }}">{{ $libelle }}</a>@endforeach
        </p>
        <div class="d25-scroll"><table class="d25-table">
            <thead><tr><th>Devis</th><th>Destinataire</th><th>Objet</th><th>Total HT</th><th>Validité</th><th>Relances</th><th>Priorité</th><th>Action</th></tr></thead>
            <tbody>
            @forelse($devis as $d)
                @php
                    $cat = \App\Services\RelancesDevis027::categorie($d, $aujourdhui);
                    $email = $d->client_email ?: $d->prospect_email;
                    $sujet = 'Devis '.$d->numero.' — '.$d->objet;
                    $corps = "Bonjour,\n\nNous revenons vers vous au sujet de notre devis ".$d->numero." (".$d->objet."), valable jusqu’au ".$d->date_validite.".\nSouhaitez-vous que nous en reparlions ?\n\nCordialement";
                @endphp
                <tr>
                    <td><a href="{{ route('commercial.devis.show', $d->id) }}">{{ $d->numero }}</a></td>
                    <td>{{ $d->client_nom ?? $d->prospect_nom ?? '—' }}</td><td>{{ $d->objet }}</td>
                    <td>{{ $m($d->total_ht) }}</td><td>{{ $d->date_validite }}</td>
                    <td>{{ $d->nb_relances }}@if($d->derniere_relance) <small>(dernière : {{ $d->derniere_relance }}, {{ $canaux[$d->dernier_canal] ?? '' }})</small>@endif @if($d->prochaine_relance)<br><small>prévue le {{ $d->prochaine_relance }}</small>@endif</td>
                    <td><span class="d25-statut d25-statut-{{ $cat === 'expire' ? 'expire' : ($cat === 'echeance' ? 'refuse' : 'envoye') }}">{{ $categories[$cat] }}</span></td>
                    <td>
                        @if($email)<a href="mailto:{{ $email }}?subject={{ rawurlencode($sujet) }}&amp;body={{ rawurlencode($corps) }}">Écrire</a>@endif
                        @if($peutEcrire)
                        <details><summary>Enregistrer une relance</summary>
                            <form method="POST" action="{{ route('commercial.devis.relancer', $d->id) }}" class="d25-bloc">@csrf
                                <input type="hidden" name="retour" value="liste">
                                <label>Date<input type="date" name="date_relance" value="{{ $aujourdhui }}" max="{{ $aujourdhui }}" required></label>
                                <label>Canal<select name="canal">@foreach($canaux as $code => $libelle)<option value="{{ $code }}">{{ $libelle }}</option>@endforeach</select></label>
                                <label>Note<input type="text" name="note" minlength="3" maxlength="500" required></label>
                                <label>Prochaine relance<input type="date" name="prochaine_relance"></label>
                                <button type="submit">Enregistrer</button>
                            </form>
                        </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">Aucun devis à relancer pour le moment.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $devis->links() }}
    </section>
</main>
@endsection
