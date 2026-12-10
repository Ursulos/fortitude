@extends('layouts.app')
@section('content')
<p><a href="{{ route('travail018.index') }}">Retour à Mon travail</a></p>
<h1>{{ $fiche->titre }}</h1>
<dl>
    <dt>Statut</dt><dd>{{ str_replace('_', ' ', $fiche->statut) }}</dd>
    <dt>Priorité</dt><dd>{{ $fiche->priorite }}</dd>
    <dt>Échéance</dt><dd>{{ $fiche->echeance_le }}</dd>
    <dt>Responsable</dt><dd>#{{ $fiche->responsable_user_id }}</dd>
    <dt>Client</dt><dd>{{ $fiche->client_id ? '#'.$fiche->client_id : 'Non rattaché' }}</dd>
    <dt>Ticket SAV</dt><dd>{{ $fiche->ticket_id ? '#'.$fiche->ticket_id : 'Non rattaché' }}</dd>
    <dt>Contrat</dt><dd>{{ $fiche->contrat_id ? '#'.$fiche->contrat_id : 'Non rattaché' }}</dd>
    <dt>Description</dt><dd style="white-space:pre-line">{{ $fiche->description }}</dd>
</dl>
@if($peutChanger && in_array($fiche->statut, ['a_faire', 'en_cours'], true))
<section class="panel">
    <h2>Mettre à jour le statut</h2>
    <form method="post" action="{{ route('travail018.statut', $fiche->id) }}">
        @csrf @method('PATCH')
        <label for="statut">Nouvel état</label>
        <select id="statut" name="statut" required>
            @if($fiche->statut === 'a_faire')<option value="en_cours">En cours</option>@endif
            <option value="terminee">Terminée</option>
            @if(\App\Support\AccesTravail018::gererEquipe(auth()->user()) || (int) $fiche->created_by === (int) auth()->id())
                <option value="annulee">Annulée</option>
            @endif
        </select>
        <button type="submit">Enregistrer</button>
    </form>
    @if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
</section>
@endif
@endsection
