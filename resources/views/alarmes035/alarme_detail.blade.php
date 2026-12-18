@extends('layouts.app')
@section('title', 'Alarme n° '.$alarme->id)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $ouverte = $alarme->statut !== 'cloturee'; $fmt = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y H:i:s') : '—'; @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Alarme n° {{ $alarme->id }} — {{ $types[$alarme->type] ?? $alarme->type }}</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a> <a class="x28-bouton" href="{{ route('operations.alarmes.abonnes.show', $alarme->abonne_id) }}">Fiche du site</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if(session('mot_de_passe_verbal'))
    <section class="x28-panel" role="status"><h2>Mot de passe verbal</h2><p><code style="font-size:1.3em;user-select:all">{{ session('mot_de_passe_verbal') }}</code></p>
        <p class="x28-note">Affiché une seule fois et tracé au journal de sécurité. Ne le notez nulle part.</p></section>
    @endif
    <section class="x28-panel">
        <p><strong>{{ $alarme->client_nom }} — {{ $alarme->site_nom }}</strong> · abonné {{ $alarme->numero_abonne }}<br>{{ $alarme->adresse }} {{ $alarme->ville }}</p>
        <p>Reçue le {{ $fmt($alarme->recu_le) }}@if($alarme->zone) · zone {{ $alarme->zone }}@endif · priorité {{ $alarme->priorite }} (cible {{ $alarme->delai_cible_secondes }} s) — <span class="x28-statut">{{ $statuts[$alarme->statut] }}</span>
            @if($alarme->prise_en_charge_le)<br>Prise en charge le {{ $fmt($alarme->prise_en_charge_le) }} par {{ $alarme->operateur_nom }} ({{ \Illuminate\Support\Carbon::parse($alarme->prise_en_charge_le)->timestamp - \Illuminate\Support\Carbon::parse($alarme->recu_le)->timestamp }} s après la réception)@endif
            @if($alarme->resultat)<br>Résultat : <strong>{{ $resultats[$alarme->resultat] }}</strong> — {{ $alarme->commentaire_cloture }}@endif</p>
        @if($alarme->consignes_operateur)<p><strong>Consignes de l’opérateur :</strong> {{ $alarme->consignes_operateur }}</p>@endif
        @if($alarme->transmetteur_reference)<p class="x28-note">Transmetteur : {{ $alarme->transmetteur_reference }}</p>@endif
    </section>

    @if($ouverte && $peutTraiter)
    <section class="x28-panel">
        @if($alarme->statut === 'nouvelle')
            <form method="POST" action="{{ route('operations.alarmes.prise-en-charge', $alarme->id) }}">@csrf<button type="submit" class="x28-bouton">Prendre en charge</button></form>
        @else
            @if($peutMotDePasse)
            <form method="POST" action="{{ route('operations.alarmes.abonnes.mot-de-passe.afficher', $alarme->abonne_id) }}" class="x28-inline">@csrf<input type="hidden" name="alarme" value="{{ $alarme->id }}"><button type="submit">Afficher le mot de passe verbal</button></form>
            @endif
            <h2>Contacts à appeler (ordre d’appel)</h2>
            <ol>@forelse($contacts as $c)<li>{{ $c->nom }} ({{ \App\Support\CatalogueAlarmes035::LIENS[$c->lien] ?? $c->lien }}) — <strong>{{ $c->telephone }}</strong></li>@empty<li>Aucun contact d’urgence enregistré pour ce site.</li>@endforelse</ol>
            <form method="POST" action="{{ route('operations.alarmes.actions', $alarme->id) }}" class="x28-bloc">@csrf
                <label>Action<select name="type">@foreach($actionsSaisies as $k)<option value="{{ $k }}">{{ $actions[$k] }}</option>@endforeach</select></label>
                <label>Contact (pour « Appel d’un contact »)<select name="contact_id"><option value="">—</option>@foreach($contacts as $c)<option value="{{ $c->id }}">{{ $c->ordre }}. {{ $c->nom }}</option>@endforeach</select></label>
                <label>Résultat de l’appel<select name="resultat"><option value="">—</option>@foreach($resultatsAppel as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label class="x28-large">Commentaire (obligatoire hors appels)<input type="text" name="commentaire" maxlength="500"></label>
                <p><button type="submit" class="x28-bouton">Ajouter au journal</button></p>
            </form>
            <form method="POST" action="{{ route('operations.alarmes.cloture', $alarme->id) }}" class="x28-bloc">@csrf
                <h2>Clôturer l’alarme</h2>
                <label>Résultat<select name="resultat">@foreach($resultats as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
                <label class="x28-large">Commentaire de clôture<input type="text" name="commentaire_cloture" minlength="3" maxlength="500" required></label>
                <p class="x28-note">Fausse alarme : exige un appel ayant joint le site ou un contact. Alarme confirmée : exige une intervention demandée.</p>
                <p><button type="submit" class="x28-bouton">Clôturer</button></p>
            </form>
        @endif
    </section>
    @endif

    <section class="x28-panel">
        <h2>Journal</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Heure</th><th>Action</th><th>Contact</th><th>Résultat</th><th>Détail</th><th>Par</th></tr></thead>
            <tbody>
            @forelse($journal as $j)
                <tr><td>{{ $fmt($j->horodatage) }}</td><td>{{ $actions[$j->type] ?? $j->type }}</td><td>{{ $j->contact_nom ?? '—' }}</td><td>{{ $j->resultat ? ($resultatsAppel[$j->resultat] ?? $j->resultat) : '—' }}</td><td>{{ $j->commentaire ?? '—' }}</td><td>{{ $j->user_nom }}</td></tr>
            @empty
                <tr><td colspan="6">Aucune action enregistrée.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
