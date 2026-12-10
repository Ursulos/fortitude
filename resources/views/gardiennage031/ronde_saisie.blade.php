@extends('layouts.app')
@section('title', 'Saisir une ronde')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude031.css') }}">
<main class="x28-page">
    <h1>Saisir une ronde — {{ $ronde->nom }}</h1>
    <p class="x28-note">La ronde doit se situer pendant la présence pointée de l’agent (vacation en cours ou terminée du même poste). Un point non renseigné est compté « non visité » et rend la ronde incomplète.
        @if($ronde->consignes)<br><strong>Consignes :</strong> {{ $ronde->consignes }}@endif</p>
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <form method="POST" action="{{ route('operations.garde.rondes.executer', $ronde->id) }}" class="x28-form">@csrf
        <section class="x28-panel x28-grille">
            <label>Vacation (agent en poste)<select name="vacation_id"><option value="">Sans vacation (agent à préciser)</option>
                @foreach($vacations as $v)<option value="{{ $v->id }}" @selected((int) old('vacation_id') === (int) $v->id)>{{ substr((string) $v->debut, 0, 16) }} — {{ $v->agent_prenom }} {{ $v->agent_nom }} ({{ $v->depart_le ? 'terminée' : 'en cours' }})</option>@endforeach</select></label>
            <label>Agent (si pas de vacation)<select name="agent_id"><option value="">—</option>@foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === (int) $a->id)>{{ $a->prenom }} {{ $a->nom }}</option>@endforeach</select></label>
            <label>Début de la ronde<input type="datetime-local" name="debut" max="{{ $maintenant }}" value="{{ old('debut', $avant) }}" required></label>
            <label>Fin de la ronde<input type="datetime-local" name="fin" max="{{ $maintenant }}" value="{{ old('fin', $maintenant) }}" required></label>
            <label class="x28-large">Observations<input type="text" name="observations" maxlength="300" value="{{ old('observations') }}"></label>
        </section>
        <section class="x28-panel">
            <h2>Points de contrôle</h2>
            <div class="x28-scroll"><table class="x28-table">
                <thead><tr><th>Point</th><th>Résultat</th><th>Note (obligatoire en cas d’anomalie)</th><th>Heure</th></tr></thead>
                <tbody>
                @foreach($points as $p)
                    <tr><td>{{ $p->ordre }}. {{ $p->libelle }}@if($p->repere) <small>({{ $p->repere }})</small>@endif</td>
                        <td><select name="controles[{{ $p->id }}][resultat]" aria-label="Résultat pour {{ $p->libelle }}">@foreach($resultats as $k => $l)<option value="{{ $k }}" @selected(old('controles.'.$p->id.'.resultat', 'ok') === $k)>{{ $l }}</option>@endforeach</select></td>
                        <td><input type="text" name="controles[{{ $p->id }}][note]" maxlength="300" value="{{ old('controles.'.$p->id.'.note') }}" aria-label="Note pour {{ $p->libelle }}"></td>
                        <td><input type="datetime-local" name="controles[{{ $p->id }}][heure]" value="{{ old('controles.'.$p->id.'.heure') }}" aria-label="Heure du contrôle de {{ $p->libelle }}"></td></tr>
                @endforeach
                </tbody>
            </table></div>
        </section>
        <p><button type="submit" class="x28-bouton">Enregistrer la ronde</button> <a href="{{ route('operations.garde.rondes') }}">Annuler</a></p>
    </form>
</main>
@endsection
