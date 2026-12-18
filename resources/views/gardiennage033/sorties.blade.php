@extends('layouts.app')
@section('title', 'Sorties de véhicules')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Sorties de véhicules</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('operations.garde.vehicules') }}">Véhicules</a> <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    @if($peutPlanifier)
    <section class="x28-panel">
        <details @if($errors->any()) open @endif><summary><strong>Enregistrer une sortie</strong></summary>
            <form method="POST" action="{{ route('operations.garde.sorties.store') }}" class="x28-bloc">@csrf
                <label>Véhicule<select name="vehicule_id" required><option value="">—</option>@foreach($vehicules as $v)<option value="{{ $v->id }}" @selected((int) old('vehicule_id') === (int) $v->id)>{{ $v->immatriculation }} — {{ $v->libelle }} ({{ number_format((int) $v->kilometrage, 0, ',', ' ') }} km)</option>@endforeach</select></label>
                <label>Conducteur<select name="agent_id" required><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
                <label>Motif<select name="motif">@foreach($motifs as $k => $l)<option value="{{ $k }}" @selected(old('motif', 'patrouille') === $k)>{{ $l }}</option>@endforeach</select></label>
                <label>Départ<input type="datetime-local" name="depart_le" max="{{ $maintenant }}" value="{{ old('depart_le', $maintenant) }}" required></label>
                <label>Kilométrage de départ (vide = dernier relevé)<input type="number" name="km_depart" min="0" max="2000000" value="{{ old('km_depart') }}"></label>
                <label>Poste concerné (facultatif)<select name="poste_id"><option value="">—</option>@foreach($postes as $p)<option value="{{ $p->id }}" @selected((int) old('poste_id') === (int) $p->id)>{{ $p->nom }}</option>@endforeach</select></label>
                <label>Incident lié (facultatif)<select name="incident_id"><option value="">—</option>@foreach($incidents as $i)<option value="{{ $i->id }}" @selected((int) old('incident_id') === (int) $i->id)>n° {{ $i->id }} — {{ \App\Services\IncidentsGarde031::TYPES[$i->type] ?? $i->type }} ({{ \Illuminate\Support\Carbon::parse($i->survenu_le)->format('d/m H:i') }})</option>@endforeach</select></label>
                <label class="x28-large">Objet de la sortie<input type="text" name="objet" minlength="3" maxlength="200" value="{{ old('objet') }}" required></label>
                <p><button type="submit" class="x28-bouton">Enregistrer la sortie</button></p>
            </form>
        </details>
    </section>
    @endif

    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.sorties') }}" class="x28-filtres">
            <label>État<select name="statut"><option value="">Tous</option>@foreach($statuts as $k => $l)<option value="{{ $k }}" @selected(($filtres['statut'] ?? '') === $k)>{{ $l }}</option>@endforeach</select></label>
            <label>Véhicule<select name="vehicule_id"><option value="">Tous</option>@foreach($tousVehicules as $v)<option value="{{ $v->id }}" @selected((int) ($filtres['vehicule_id'] ?? 0) === (int) $v->id)>{{ $v->immatriculation }}</option>@endforeach</select></label>
            <label>Du<input type="date" name="du" value="{{ $filtres['du'] ?? '' }}"></label>
            <label>Au<input type="date" name="au" value="{{ $filtres['au'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>N°</th><th>Véhicule</th><th>Conducteur</th><th>Motif et objet</th><th>Départ</th><th>Retour</th><th>Distance</th><th>État</th>@if($peutPlanifier)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($sorties as $s)
                <tr>
                    <td>{{ $s->id }}</td><td>{{ $s->immatriculation }}<br><small>{{ $s->vehicule_libelle }}</small></td><td>{{ trim(($s->agent_prenom ?? '').' '.($s->agent_nom ?? '')) ?: '—' }}</td>
                    <td>{{ $motifs[$s->motif] ?? $s->motif }}<br><small>{{ $s->objet }}@if($s->poste_nom) · {{ $s->poste_nom }}@endif</small></td>
                    <td>{{ \Illuminate\Support\Carbon::parse($s->depart_le)->format('d/m/Y H:i') }}<br><small>{{ number_format((int) $s->km_depart, 0, ',', ' ') }} km</small></td>
                    <td>@if($s->retour_le){{ \Illuminate\Support\Carbon::parse($s->retour_le)->format('d/m/Y H:i') }}<br><small>{{ number_format((int) $s->km_retour, 0, ',', ' ') }} km</small>@else — @endif</td>
                    <td>@if($s->km_retour !== null){{ number_format((int) $s->km_retour - (int) $s->km_depart, 0, ',', ' ') }} km @else — @endif</td>
                    <td><span class="x28-statut">{{ $statuts[$s->statut] }}</span>@if($s->statut === 'annulee' && $s->observations)<br><small>{{ $s->observations }}</small>@endif</td>
                    @if($peutPlanifier)
                    <td class="x28-actions">
                        @if($s->statut === 'en_cours')
                        <form method="POST" action="{{ route('operations.garde.sorties.terminer', $s->id) }}" class="x28-inline">@csrf
                            <input type="number" name="km_retour" min="{{ (int) $s->km_depart }}" max="2000000" placeholder="km retour" aria-label="Kilométrage de retour" required>
                            <button type="submit">Retour</button></form>
                        <form method="POST" action="{{ route('operations.garde.sorties.annuler', $s->id) }}" class="x28-inline">@csrf
                            <input type="text" name="motif_annulation" minlength="3" maxlength="300" placeholder="motif" aria-label="Motif d’annulation" required>
                            <button type="submit">Annuler</button></form>
                        @endif
                    </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutPlanifier ? 9 : 8 }}">Aucune sortie.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $sorties->links() }}
    </section>
</main>
@endsection
