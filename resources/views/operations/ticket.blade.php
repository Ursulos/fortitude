@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<p><a href="{{ route('operations.index') }}">Retour aux opérations</a></p>
<h1>Ticket {{ $ticket->reference }}</h1>
@include('exploitation029.sla_ticket', ['ticket' => $ticket])
@if($errors->any())<div class="crm-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<section class="detail-panel"><h2>{{ $ticket->objet }}</h2>
<p>Type : {{ $ticket->type }} · Priorité : {{ $ticket->priorite }} · Statut : <strong>{{ str_replace('_', ' ', $ticket->statut) }}</strong></p>
<p>Client : @if($client)<a href="{{ route('clients.360', $client->id) }}">{{ $client->code }} — {{ $client->nom }}</a>@else Indisponible @endif</p>
<p>Site : {{ $site->nom ?? 'Non défini' }} · Contrat : {{ $ticket->contrat_id ?: 'Aucun' }} · Réclamation : {{ $ticket->reclamation_id ?: 'Aucune' }}</p>
<p>Date de demande : {{ $ticket->date_demande }}</p><p>{{ $ticket->description }}</p>
@can('update', $ticket)
@if($ticket->statut!=='ferme')<form method="post" action="{{ route('operations.tickets.statut', $ticket) }}">@csrf @method('PATCH')
<label>Changer le statut<select name="statut" required>
@foreach(['en_cours'=>'En cours','resolu'=>'Résolu','ferme'=>'Fermé'] as $k=>$v)<option value="{{ $k }}">{{ $v }}</option>@endforeach
</select></label><button type="submit">Enregistrer le statut</button></form>@endif
@endcan
</section>
<section class="detail-panel"><h2>Interventions</h2><div class="table-scroll"><table><thead><tr><th>Date prévue</th><th>Technicien</th><th>Statut</th><th>Résultat</th><th>Compte rendu</th></tr></thead><tbody>
@forelse($interventions as $intervention)<tr><td>{{ $intervention->date_prevue }}</td><td>{{ $intervention->technicien_id ?: 'Non affecté' }}</td><td>{{ $intervention->statut }}</td><td>{{ $intervention->resultat ?: 'Non renseigné' }}</td><td>{{ $intervention->compte_rendu ?: 'À remplir' }}
@can('update', $ticket)
@if($intervention->statut==='planifiee' && $ticket->statut!=='ferme')
<form method="post" action="{{ route('operations.interventions.terminer', [$ticket, $intervention]) }}">@csrf @method('PATCH')
<label>Date réalisée<input type="datetime-local" name="date_realisation" required value="{{ old('date_realisation', date('Y-m-d\TH:i')) }}"></label>
<label>Compte rendu sans secrets<textarea name="compte_rendu" maxlength="5000" required>{{ old('compte_rendu') }}</textarea></label>
<label>Résultat<select name="resultat"><option value="resolu">Résolu</option><option value="a_suivre">À suivre</option></select></label>
<button type="submit">Terminer l'intervention</button></form>
<p><a href="{{ route('operations.interventions.cloture', [$ticket, $intervention]) }}">Clôture détaillée : équipements, matériel, temps passé</a></p>
@endif
@endcan
</td></tr>@empty<tr><td colspan="5">Aucune intervention.</td></tr>@endforelse
</tbody></table></div></section>
@can('update', $ticket)
@if(in_array($ticket->statut, ['ouvert','en_cours'], true))
<section class="detail-panel"><h2>Planifier une intervention</h2>
<form method="post" action="{{ route('operations.interventions.store', $ticket) }}" class="crm-form">@csrf
<label>Date prévue<input type="datetime-local" name="date_prevue" required value="{{ old('date_prevue') }}"></label>
<label>Intervenant de la société<select name="technicien_id"><option value="">À affecter</option>@foreach($techniciens as $technicien)<option value="{{ $technicien->id }}">{{ $technicien->nom }}</option>@endforeach</select></label>
<button type="submit">Planifier</button></form></section>
@endif
@endcan
<p class="muted">La clôture simple ne génère aucun mouvement de stock ni facture ; la clôture détaillée enregistre dans le stock le matériel posé, consommé ou retiré. Les décisions de clôture sont manuelles et tracées.</p>
@endsection
