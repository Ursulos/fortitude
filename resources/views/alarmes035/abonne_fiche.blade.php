@extends('layouts.app')
@section('title', 'Abonné '.$a->numero_abonne)
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Abonné {{ $a->numero_abonne }} — {{ $a->client_nom }}</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.alarmes.abonnes') }}">Abonnés</a> <a class="x28-bouton" href="{{ route('operations.alarmes.index') }}">Télésurveillance</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if(session('mot_de_passe_verbal'))
    <section class="x28-panel" role="status"><h2>Mot de passe verbal</h2><p><code style="font-size:1.3em;user-select:all">{{ session('mot_de_passe_verbal') }}</code></p>
        <p class="x28-note">Affiché une seule fois et tracé au journal de sécurité.</p></section>
    @endif
    <section class="x28-panel">
        <p><strong>{{ $a->site_nom }}</strong> — {{ $a->adresse }} {{ $a->ville }} · <span class="x28-statut">{{ $statutsAbonne[$a->statut] }}</span></p>
        <p>30 derniers jours : {{ $total30 }} alarme(s), dont <strong class="{{ $fausses30 >= $seuil ? 'x30-alerte' : '' }}">{{ $fausses30 }} fausse(s)</strong>@if($fausses30 >= $seuil) — visite technique ou formation du client à prévoir @endif</p>
        @if($peutGerer)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.update', $a->id) }}" class="x28-bloc">@csrf @method('PUT')
            <label>Numéro d’abonné<input type="text" name="numero_abonne" maxlength="30" value="{{ old('numero_abonne', $a->numero_abonne) }}" required></label>
            <label>Contrat<select name="contrat_id"><option value="">—</option>@foreach($contrats as $c)<option value="{{ $c->id }}" @selected((int) old('contrat_id', $a->contrat_id) === (int) $c->id)>{{ $c->reference }}</option>@endforeach</select></label>
            <label>Transmetteur<input type="text" name="transmetteur_reference" maxlength="80" value="{{ old('transmetteur_reference', $a->transmetteur_reference) }}"></label>
            <label class="x28-large">Consignes pour l’opérateur<input type="text" name="consignes_operateur" maxlength="1000" value="{{ old('consignes_operateur', $a->consignes_operateur) }}"></label>
            <p><button type="submit" class="x28-bouton">Enregistrer</button></p>
        </form>
        <form method="POST" action="{{ route('operations.alarmes.abonnes.statut', $a->id) }}" class="x28-inline">@csrf
            <select name="statut" aria-label="Nouvel état">@foreach($statutsAbonne as $k => $l)@if($k !== $a->statut)<option value="{{ $k }}">{{ $l }}</option>@endif @endforeach</select><button type="submit">Changer l’état</button></form>
        @else
        <p>@if($a->consignes_operateur)<strong>Consignes :</strong> {{ $a->consignes_operateur }}@endif</p>
        @endif
    </section>
    <section class="x28-panel">
        <h2>Mot de passe verbal (levée de doute)</h2>
        <p>{{ $a->mot_de_passe_defini ? 'Un mot de passe est défini (chiffré, jamais affiché dans les listes ni les exports).' : 'Aucun mot de passe défini.' }}</p>
        @if($peutDefinir)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.mot-de-passe', $a->id) }}" class="x28-inline">@csrf
            <input type="password" name="mot_de_passe_verbal" minlength="4" maxlength="40" autocomplete="off" placeholder="nouveau mot de passe verbal" aria-label="Nouveau mot de passe verbal" required>
            <button type="submit">{{ $a->mot_de_passe_defini ? 'Remplacer' : 'Définir' }}</button></form>
        @endif
        @if($peutAfficher && $a->mot_de_passe_defini)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.mot-de-passe.afficher', $a->id) }}" class="x28-inline">@csrf<button type="submit">Afficher</button></form>
        @endif
    </section>
    <section class="x28-panel">
        <h2>Contacts d’urgence (ordre d’appel)</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Ordre</th><th>Nom</th><th>Lien</th><th>Téléphone</th><th>État</th>@if($peutGerer)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($contacts as $c)
                <tr><td>{{ $c->ordre }}</td><td>{{ $c->nom }}</td><td>{{ $liens[$c->lien] ?? $c->lien }}</td><td>{{ $c->telephone }}</td><td>{{ $c->actif ? 'Actif' : 'Désactivé' }}</td>
                    @if($peutGerer)<td><form method="POST" action="{{ route('operations.alarmes.abonnes.contacts.etat', [$a->id, $c->id]) }}" class="x28-inline">@csrf<input type="hidden" name="actif" value="{{ $c->actif ? 0 : 1 }}"><button type="submit">{{ $c->actif ? 'Désactiver' : 'Réactiver' }}</button></form></td>@endif</tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 6 : 5 }}">Aucun contact : ajoutez au moins un contact avant d’activer la surveillance.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if($peutGerer)
        <form method="POST" action="{{ route('operations.alarmes.abonnes.contacts.store', $a->id) }}" class="x28-bloc">@csrf
            <label>Nom<input type="text" name="nom" maxlength="100" required></label>
            <label>Lien<select name="lien">@foreach($liens as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></label>
            <label>Téléphone<input type="text" name="telephone" maxlength="40" required></label>
            <p><button type="submit" class="x28-bouton">Ajouter (en dernier dans l’ordre d’appel)</button></p>
        </form>
        @endif
    </section>
    <section class="x28-panel">
        <h2>Dernières alarmes</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Reçue</th><th>Type</th><th>État</th><th>Résultat</th></tr></thead>
            <tbody>
            @forelse($alarmes as $al)
                <tr><td><a href="{{ route('operations.alarmes.show', $al->id) }}">{{ $al->id }}</a></td><td>{{ \Illuminate\Support\Carbon::parse($al->recu_le)->format('d/m/Y H:i') }}</td><td>{{ $types[$al->type] ?? $al->type }}</td>
                    <td>{{ $statuts[$al->statut] }}</td><td>{{ $al->resultat ? $resultats[$al->resultat] : '—' }}</td></tr>
            @empty
                <tr><td colspan="5">Aucune alarme.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
