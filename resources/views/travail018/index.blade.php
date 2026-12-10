@extends('layouts.app')
@section('content')
<h1>Mon travail</h1>
<p>Suivi des tâches de la société active, échéances et notifications internes.</p>
<div class="stats">
    <section class="stat"><small>Mes tâches ouvertes</small><strong>{{ $mesOuvertes }}</strong></section>
    <section class="stat"><small>Mes tâches en retard</small><strong>{{ $mesRetards }}</strong></section>
    <section class="stat"><small>Mes notifications non lues</small><strong>{{ $nonLues }}</strong></section>
</div>
<nav aria-label="Filtres des tâches">
    <a href="{{ route('travail018.index', ['statut' => 'ouvertes']) }}">Ouvertes</a> ·
    <a href="{{ route('travail018.index', ['statut' => 'terminee']) }}">Terminées</a> ·
    <a href="{{ route('travail018.index', ['statut' => 'annulee']) }}">Annulées</a> ·
    <a href="{{ route('travail018.index', ['statut' => 'toutes']) }}">Toutes</a>
</nav>
<section class="panel" style="overflow-x:auto">
    <h2>Tâches</h2>
    <table>
        <thead><tr><th>Échéance</th><th>Tâche</th><th>Priorité</th><th>État</th><th>Responsable</th></tr></thead>
        <tbody>
        @forelse($taches as $tache)
            <tr>
                <td>{{ $tache->echeance_le }}</td>
                <td><a href="{{ route('travail018.show', $tache->id) }}">{{ $tache->titre }}</a></td>
                <td>{{ str_replace('_', ' ', $tache->priorite) }}</td>
                <td>{{ str_replace('_', ' ', $tache->statut) }}</td>
                <td>#{{ $tache->responsable_user_id }}</td>
            </tr>
        @empty
            <tr><td colspan="5">Aucune tâche dans cette sélection.</td></tr>
        @endforelse
        </tbody>
    </table>
    {{ $taches->links() }}
</section>
@if($peutEcrire)
<section class="panel">
    <h2>Créer une tâche</h2>
    <p>Le responsable doit disposer d'un accès à la société active.</p>
    <form method="post" action="{{ route('travail018.store') }}">
        @csrf
        <p><label for="titre">Titre</label><input id="titre" name="titre" maxlength="180" required value="{{ old('titre') }}"></p>
        <p><label for="description">Description</label><textarea id="description" name="description" maxlength="5000">{{ old('description') }}</textarea></p>
        <p><label for="responsable_user_id">Responsable</label>
            <select id="responsable_user_id" name="responsable_user_id" required>
                <option value="">Choisir</option>
                @foreach($utilisateurs as $u)
                    <option value="{{ $u->id }}" @selected((string) old('responsable_user_id') === (string) $u->id)>{{ $u->nom }}</option>
                @endforeach
            </select></p>
        <p><label for="priorite">Priorité</label>
            <select id="priorite" name="priorite" required>
                @foreach(['normale'=>'Normale','haute'=>'Haute','urgente'=>'Urgente'] as $valeur=>$libelle)
                    <option value="{{ $valeur }}" @selected(old('priorite', 'normale') === $valeur)>{{ $libelle }}</option>
                @endforeach
            </select></p>
        <p><label for="echeance_le">Date d'échéance</label>
            <input id="echeance_le" type="date" name="echeance_le" required value="{{ old('echeance_le', now()->addWeek()->toDateString()) }}"></p>
        <p><label for="client_id">Client (facultatif)</label>
            <select id="client_id" name="client_id"><option value="">Aucun</option>
            @foreach($clients as $client)
                <option value="{{ $client->id }}" @selected((string) old('client_id') === (string) $client->id)>{{ $client->code }} · {{ $client->nom }}</option>
            @endforeach
            </select></p>
        <p><label for="ticket_id">ID ticket SAV (facultatif)</label><input id="ticket_id" type="number" min="1" name="ticket_id" value="{{ old('ticket_id') }}"></p>
        <p><label for="contrat_id">ID contrat (facultatif)</label><input id="contrat_id" type="number" min="1" name="contrat_id" value="{{ old('contrat_id') }}"></p>
        <button type="submit">Enregistrer la tâche</button>
    </form>
    @if($errors->any())<div role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
</section>
@endif
<section class="panel">
    <h2>Notifications internes</h2>
    <table><thead><tr><th>Date</th><th>Notification</th><th>État</th><th>Action</th></tr></thead><tbody>
    @forelse($notifications as $notification)
        <tr>
            <td>{{ $notification->created_at }}</td>
            <td>{{ $notification->titre }} · {{ $notification->corps }}</td>
            <td>{{ $notification->lue_at ? 'Lue' : 'Non lue' }}</td>
            <td>
                @if($notification->lien && str_starts_with($notification->lien, '/travail/taches/'))
                    <a href="{{ $notification->lien }}">Consulter</a>
                @endif
                @if(!$notification->lue_at && $peutEcrire)
                    <form method="post" action="{{ route('travail018.notifications.lire', $notification->id) }}">@csrf @method('PATCH')
                        <button type="submit">Marquer comme lue</button></form>
                @endif
            </td>
        </tr>
    @empty
        <tr><td colspan="4">Aucune notification pour cette société.</td></tr>
    @endforelse
    </tbody></table>
</section>
@endsection
