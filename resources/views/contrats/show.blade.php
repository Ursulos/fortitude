@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<p><a href="{{ route('contrats.index') }}">Retour aux contrats</a></p>
<h1>Contrat {{ $contrat->reference }}</h1>
@if($errors->any())<div class="crm-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<p>{{ $contrat->objet }} · État : <strong>{{ $contrat->statut }}</strong></p>
<div class="crm-grid"><section class="detail-panel"><h2>Informations</h2>
<p>Client : @if($client)<a href="{{ route('clients.360', $client->id) }}">{{ $client->code }} — {{ $client->nom }}</a>@else Client manquant @endif</p>
<p>Début : {{ $contrat->date_debut }} · Fin : {{ $contrat->date_fin ?: 'Non définie' }}</p>
<p>Périodicité : {{ $contrat->periodicite }}</p>
<p>Montant prévisionnel HT par période : <strong>{{ \App\Support\Montant::afficher($contrat->montant_ht_previsionnel) }}</strong></p>
<p>Proforma validée liée : {{ $proforma ? ($proforma->numero_proforma ?: '#'.$proforma->id).' ('.$proforma->date_validation.')' : 'Aucune' }}</p>
<p>Notes : {{ $contrat->notes ?: 'Aucune' }}</p>
<p class="muted">Un contrat actif ou une échéance prête n'émet aucune facture V2 et ne change pas les montants du CA signé.</p>
</section><section class="detail-panel"><h2>Actions sur le contrat</h2>
@can('update', $contrat)
@if($contrat->statut==='brouillon' || $contrat->statut==='suspendu')
<form method="post" action="{{ route('contrats.statut', $contrat) }}">@csrf @method('PATCH')<input type="hidden" name="statut" value="actif"><button type="submit">{{ $contrat->statut==='brouillon' ? 'Activer' : 'Réactiver' }} le contrat</button></form>
@endif
@if($contrat->statut==='actif')
<form method="post" action="{{ route('contrats.statut', $contrat) }}">@csrf @method('PATCH')<input type="hidden" name="statut" value="suspendu"><button type="submit">Suspendre</button></form>
@endif
@if(in_array($contrat->statut, ['actif','suspendu'],true))
<form method="post" action="{{ route('contrats.statut', $contrat) }}">@csrf @method('PATCH')<input type="hidden" name="statut" value="clos"><button type="submit">Clore le contrat</button></form>
@endif
@if($contrat->statut==='actif')
<form method="post" action="{{ route('contrats.planifier', $contrat) }}">@csrf<button type="submit">Planifier jusqu'à 12 prochaines échéances</button></form>
@endif
@else<p class="muted">Vous disposez d'un accès en lecture seule.</p>@endcan
</section></div>
<section class="detail-panel"><h2>Échéances de préparation (aucune facture émise)</h2><div class="table-scroll"><table><thead><tr><th>Numéro</th><th>Début</th><th>Fin</th><th>Date prévue</th><th>Prévision HT</th><th>État</th><th>Action</th></tr></thead><tbody>
@forelse($echeances as $echeance)<tr><td>{{ $echeance->numero_periode }}</td><td>{{ $echeance->date_debut_periode }}</td><td>{{ $echeance->date_fin_periode }}</td><td>{{ $echeance->date_prevue }}</td><td>{{ \App\Support\Montant::afficher($echeance->montant_ht_previsionnel) }}</td><td>{{ str_replace('_',' ',$echeance->statut) }}</td><td>
@can('update',$contrat)@if($contrat->statut==='actif' && $echeance->statut==='planifiee')
<form method="post" action="{{ route('contrats.echeances.preparer', [$contrat, $echeance]) }}">@csrf @method('PATCH')<button type="submit">Prête à contrôler</button></form>
@endif@endcan
</td></tr>
@empty<tr><td colspan="7">Aucune échéance.</td></tr>@endforelse</tbody></table></div>{{ $echeances->links() }}</section>
@endsection
