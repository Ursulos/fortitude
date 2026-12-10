@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<h1>Opérations · SAV · Installations · Maintenance</h1>
<p class="muted">Aucune facture ni SLA automatique n'est déclenché ; le stock n'est mouvementé que par une clôture détaillée d'intervention. <a href="{{ route('operations.parc.index') }}">Parc d'équipements</a> · <a href="{{ route('operations.preventif.index') }}">Maintenance préventive</a> · <a href="{{ route('operations.planning.index') }}">Planning des techniciens</a> · <a href="{{ route('operations.tableau.index') }}">Tableau de bord</a> · <a href="{{ route('operations.sla.edit') }}">Délais (SLA)</a></p>
@if($errors->any())<div class="crm-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<section class="detail-panel"><h2>Tickets clients</h2><div class="table-scroll"><table><thead><tr><th>Référence</th><th>Client</th><th>Type</th><th>Priorité</th><th>Statut</th><th>Date</th></tr></thead><tbody>
@forelse($tickets as $ticket)<tr><td><a href="{{ route('operations.tickets.show', $ticket) }}">{{ $ticket->reference }}</a></td><td>{{ $noms[$ticket->client_id] ?? 'Client absent' }}</td><td>{{ $ticket->type }}</td><td>{{ $ticket->priorite }}</td><td>{{ str_replace('_', ' ', $ticket->statut) }}</td><td>{{ $ticket->date_demande }}</td></tr>
@empty<tr><td colspan="6">Aucun ticket pour cette société.</td></tr>@endforelse
</tbody></table></div>{{ $tickets->links() }}</section>
@can('create', \App\Models\TicketService::class)
<section class="detail-panel"><h2>Ouvrir un ticket</h2><p class="muted">Ne jamais saisir de codes d'alarme, mots de passe, clés ou informations sensibles dans les champs libres.</p>
<form method="post" action="{{ route('operations.tickets.store') }}" class="crm-form">@csrf
<label>Référence<input required name="reference" maxlength="60" value="{{ old('reference') }}"></label>
<label>Client<select required name="client_id"><option value="">Sélectionner</option>@foreach($clients as $client)<option value="{{ $client->id }}" @selected((string)old('client_id')===(string)$client->id)>{{ $client->code }} — {{ $client->nom }}</option>@endforeach</select></label>
<label>Site (facultatif)<select name="site_client_id"><option value="">Aucun</option>@foreach($sites as $site)<option value="{{ $site->id }}" @selected((string)old('site_client_id')===(string)$site->id)>{{ $site->nom }} · Client #{{ $site->client_id }}</option>@endforeach</select></label>
<label>Contrat (facultatif)<select name="contrat_id"><option value="">Aucun</option>@foreach($contrats as $contrat)<option value="{{ $contrat->id }}" @selected((string)old('contrat_id')===(string)$contrat->id)>{{ $contrat->reference }} · Client #{{ $contrat->client_id }}</option>@endforeach</select></label>
<label>Réclamation V2 (facultative)<select name="reclamation_id"><option value="">Aucune</option>@foreach($reclamations as $reclamation)<option value="{{ $reclamation->id }}" @selected((string)old('reclamation_id')===(string)$reclamation->id)>#{{ $reclamation->id }} · Client #{{ $reclamation->client_id }} — {{ $reclamation->motif }}</option>@endforeach</select></label>
<label>Type<select required name="type">@foreach(['installation'=>'Installation','panne'=>'Panne','maintenance'=>'Maintenance','controle'=>'Contrôle','autre'=>'Autre'] as $k=>$v)<option value="{{ $k }}" @selected(old('type','panne')===$k)>{{ $v }}</option>@endforeach</select></label>
<label>Priorité<select name="priorite" required>@foreach(['normale'=>'Normale','haute'=>'Haute','urgente'=>'Urgente'] as $k=>$v)<option value="{{ $k }}" @selected(old('priorite','normale')===$k)>{{ $v }}</option>@endforeach</select></label>
<label>Date de demande<input type="date" name="date_demande" required value="{{ old('date_demande', date('Y-m-d')) }}"></label>
<label>Objet<input name="objet" maxlength="200" required value="{{ old('objet') }}"></label>
<label>Description sans secrets<textarea name="description" maxlength="5000" required>{{ old('description') }}</textarea></label>
<button type="submit">Créer le ticket</button>
</form></section>
@endcan
<section class="detail-panel"><h2>Interventions planifiées</h2><div class="table-scroll"><table><thead><tr><th>Date prévue</th><th>Ticket</th><th>Intervenant</th><th>État</th></tr></thead><tbody>
@forelse($interventions as $intervention)<tr><td>{{ $intervention->date_prevue }}</td><td><a href="{{ route('operations.tickets.show', $intervention->ticket_id) }}">Ticket #{{ $intervention->ticket_id }}</a></td><td>{{ $intervention->technicien_id ?: 'Non affecté' }}</td><td>{{ $intervention->statut }}</td></tr>
@empty<tr><td colspan="4">Aucune intervention planifiée.</td></tr>@endforelse
</tbody></table></div></section>
<section class="detail-panel"><h2>Maintenance préventive</h2><div class="table-scroll"><table><thead><tr><th>Prochaine visite</th><th>Client</th><th>Site</th><th>Objet</th><th>Périodicité</th></tr></thead><tbody>
@forelse($plans as $plan)<tr><td>{{ $plan->prochaine_visite }}</td><td>{{ $noms[$plan->client_id] ?? 'Client absent' }}</td><td>#{{ $plan->site_client_id }}</td><td>{{ $plan->objet }}</td><td>{{ $plan->periodicite }}</td></tr>
@empty<tr><td colspan="5">Aucun plan de maintenance.</td></tr>@endforelse
</tbody></table></div></section>
@can('create', \App\Models\TicketService::class)
<section class="detail-panel"><h2>Planifier une maintenance</h2><p class="muted">La date suivante est saisie manuellement. Aucun rappel ou renouvellement automatique dans ce lot.</p>
<form method="post" action="{{ route('operations.maintenance.store') }}" class="crm-form">@csrf
<label>Client<select name="client_id" required><option value="">Sélectionner</option>@foreach($clients as $client)<option value="{{ $client->id }}" @selected((string)old('client_id')===(string)$client->id)>{{ $client->code }} — {{ $client->nom }}</option>@endforeach</select></label>
<label>Site<select name="site_client_id" required><option value="">Sélectionner</option>@foreach($sites as $site)<option value="{{ $site->id }}" @selected((string)old('site_client_id')===(string)$site->id)>{{ $site->nom }} · Client #{{ $site->client_id }}</option>@endforeach</select></label>
<label>Contrat (facultatif)<select name="contrat_id"><option value="">Aucun</option>@foreach($contrats as $contrat)<option value="{{ $contrat->id }}" @selected((string)old('contrat_id')===(string)$contrat->id)>{{ $contrat->reference }} · Client #{{ $contrat->client_id }}</option>@endforeach</select></label>
<label>Objet<input name="objet" maxlength="200" required value="{{ old('objet') }}"></label>
<label>Périodicité<select name="periodicite" required>@foreach(['mensuel'=>'Mensuelle','trimestriel'=>'Trimestrielle','semestriel'=>'Semestrielle','annuel'=>'Annuelle'] as $k=>$v)<option value="{{ $k }}" @selected(old('periodicite','annuel')===$k)>{{ $v }}</option>@endforeach</select></label>
<label>Prochaine visite<input type="date" name="prochaine_visite" required value="{{ old('prochaine_visite') }}"></label>
<label>Notes sans secrets<textarea maxlength="3000" name="observations">{{ old('observations') }}</textarea></label>
<button type="submit">Enregistrer le plan</button>
</form></section>
@endcan
@endsection
