@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021j.css') }}?v=1">
<main class="re21">
    <header class="re21-heading"><div><p class="re21-subtitle">GESTION CONTRACTUELLE · PAR SOCIÉTÉ</p><h1>Résiliations, suspensions et retraits</h1>
        <p>Du contrat jusqu'à la restitution physique du matériel. Les impayés restent suivis dans le recouvrement.</p></div>
        <a href="{{ route('stock021i.index') }}">Consulter le stock</a>
    </header>
    @if(session('succes'))<p class="re21-notice" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="re21-alert" role="alert"><strong>Vérifier les informations</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form method="get" action="{{ route('resiliations021j.index') }}" class="re21-filter">
        <label>Statut <select name="statut"><option value="">Tous</option>
            @foreach(['demande'=>'Demandes','validee'=>'Validées','cloturee'=>'Clôturées','annulee'=>'Annulées'] as $code=>$libelle)
            <option value="{{ $code }}" @selected(($f['statut'] ?? '')===$code)>{{ $libelle }}</option>@endforeach
        </select></label><button>Filtrer</button>
    </form>
    <section class="re21-card"><h2>Dossiers</h2><div class="re21-table"><table><thead><tr><th>Référence</th><th>Client / contrat</th><th>Type</th><th>Date d'effet</th><th>État</th><th></th></tr></thead><tbody>
        @forelse($dossiers as $d)<tr><td>{{ $d->reference_demande }}</td><td>{{ $d->client_nom }}<small>{{ $d->contrat_reference }}</small></td>
            <td>{{ ucfirst($d->nature) }}</td><td>{{ $d->date_effet }}</td><td>{{ $d->statut }}</td>
            <td><a href="{{ route('resiliations021j.show', $d->id) }}">Ouvrir</a></td></tr>
        @empty<tr><td colspan="6">Aucune demande de résiliation correspondant au filtre.</td></tr>@endforelse
    </tbody></table></div>{{ $dossiers->links() }}</section>
    @if($peutDemander)
        <details class="re21-card" @if($errors->any()) open @endif><summary>Nouvelle demande <small>Formulaire replié par défaut</small></summary>
            <form class="re21-form" method="post" action="{{ route('resiliations021j.store') }}">@csrf
                <label>Contrat <select name="contrat_id" required><option value="">Sélectionner un contrat</option>
                @foreach($contrats as $c)<option value="{{ $c->id }}" @selected(old('contrat_id')==$c->id)>{{ $c->reference }} — {{ $c->client_nom }} ({{ $c->statut }})</option>@endforeach
                </select></label>
                <label>Type <select name="nature" required><option value="resiliation" @selected(old('nature')==='resiliation')>Résiliation définitive</option>
                    <option value="suspension" @selected(old('nature')==='suspension')>Suspension</option>
                    <option value="retrait" @selected(old('nature')==='retrait')>Retrait de matériel (contrat maintenu)</option></select></label>
                <label>Date d'effet <input type="date" name="date_effet" required value="{{ old('date_effet', now()->toDateString()) }}"></label>
                <label>Référence de la demande <input name="reference_demande" maxlength="80" required value="{{ old('reference_demande') }}"></label>
                <label>Motif <input name="motif" maxlength="180" required value="{{ old('motif') }}"></label>
                <label>Observations <textarea name="observations" rows="3" maxlength="4000">{{ old('observations') }}</textarea></label>
                <div class="re21-wide"><button type="submit">Enregistrer la demande</button><p>La création ne résilie pas immédiatement le contrat. La direction valide explicitement la prise d'effet.</p></div>
            </form>
        </details>
    @endif
</main>
@endsection
