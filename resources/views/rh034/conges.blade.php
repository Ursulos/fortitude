@extends('layouts.app')
@section('title', 'Congés')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
@php $nb = fn ($x) => rtrim(rtrim(number_format((float) $x, 1, ',', ' '), '0'), ',') ?: '0'; @endphp
<main class="x28-page">
    <div class="x28-entete"><h1>Congés</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('rh.salaries') }}">Dossiers du personnel</a> <a class="x28-bouton" href="{{ route('rh.index') }}">Ressources humaines</a></p></div>
    <p class="x28-note">Jours comptés en jours ouvrables (lundi au samedi). Les jours fériés ne sont pas déduits automatiquement : réduisez le nombre de jours à la saisie si besoin. Ne saisissez aucun détail médical.</p>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if($peutGerer)
    <section class="x28-panel">
        <details @if($errors->any()) open @endif><summary><strong>Enregistrer une demande de congé</strong></summary>
            <form method="POST" action="{{ route('rh.conges.store') }}" class="x28-bloc">@csrf
                <label>Salarié<select name="salarie_id" required><option value="">—</option>@foreach($salaries as $s)<option value="{{ $s->id }}" @selected((int) old('salarie_id') === (int) $s->id)>{{ $s->prenom }} {{ $s->nom }} — solde {{ $annee }} : {{ $nb($soldes[$s->id]['disponible']) }} j</option>@endforeach</select></label>
                <label>Type<select name="type">@foreach($types as $k => $l)<option value="{{ $k }}" @selected(old('type', 'annuel') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Du<input type="date" name="debut" value="{{ old('debut') }}" required></label>
                <label>Au (inclus)<input type="date" name="fin" value="{{ old('fin') }}" required></label>
                <label>Jours (vide = jours ouvrables de la période)<input type="text" name="jours" inputmode="decimal" maxlength="5" value="{{ old('jours') }}"></label>
                <label class="x28-large">Motif (facultatif)<input type="text" name="motif" maxlength="300" value="{{ old('motif') }}"></label>
                <p><button type="submit" class="x28-bouton">Enregistrer la demande</button></p>
            </form>
        </details>
    </section>
    @endif

    <section class="x28-panel">
        <form method="GET" action="{{ route('rh.conges') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Type<select name="type"><option value="">Tous</option>@foreach($types as $k => $l)<option value="{{ $k }}" @selected(($filtres['type'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Salarié<select name="salarie_id"><option value="">Tous</option>@foreach($salaries as $s)<option value="{{ $s->id }}" @selected((int) ($filtres['salarie_id'] ?? 0) === (int) $s->id)>{{ $s->prenom }} {{ $s->nom }}</option>@endforeach</select></label>
            <label>Année<input type="number" name="annee" min="2000" max="2100" value="{{ $filtres['annee'] ?? '' }}" placeholder="{{ $annee }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Salarié</th><th>Type</th><th>Période</th><th>Jours</th><th>État</th><th>Décision</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($conges as $c)
                <tr>
                    <td>{{ $c->id }}</td><td>{{ $c->salarie_prenom }} {{ $c->salarie_nom }}<br><small>{{ $c->matricule }}</small></td><td>{{ $types[$c->type] ?? $c->type }}@if($c->motif)<br><small>{{ $c->motif }}</small>@endif</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($c->debut)->format('d/m/Y') }} → {{ \Illuminate\Support\Carbon::parse($c->fin)->format('d/m/Y') }}</td><td>{{ $nb($c->jours) }}</td>
                    <td><span class="x28-statut">{{ $statuts[$c->statut] }}</span></td>
                    <td>@if($c->decideur_nom){{ $c->decideur_nom }}<br><small>{{ $c->decide_le ? \Illuminate\Support\Carbon::parse($c->decide_le)->format('d/m/Y H:i') : '' }}</small>@endif @if($c->motif_decision)<br><small>{{ $c->motif_decision }}</small>@endif @if(! $c->decideur_nom && ! $c->motif_decision) — @endif</td>
                    @if($peutGerer)
                    <td class="x28-actions">
                        @if($c->statut === 'demande' && $peutDecider)
                        <form method="POST" action="{{ route('rh.conges.decision', $c->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_decision" maxlength="300" placeholder="motif (obligatoire si refus)" aria-label="Motif de la décision">
                            <button type="submit" name="decision" value="approuve">Approuver</button>
                            <button type="submit" name="decision" value="refuse">Refuser</button></form>
                        @endif
                        @if($c->statut === 'demande' || ($c->statut === 'approuve' && (string) $c->debut > $aujourdhui))
                        <form method="POST" action="{{ route('rh.conges.annuler', $c->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_annulation" minlength="3" maxlength="300" placeholder="motif d’annulation" aria-label="Motif d’annulation" required>
                            <button type="submit">Annuler</button></form>
                        @endif
                    </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 8 : 7 }}">Aucun congé.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $conges->links() }}
    </section>
</main>
@endsection
