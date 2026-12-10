@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<p><a href="{{ route('commercial.index') }}">Retour à la gestion commerciale</a></p>
<h1>{{ $prospect->nom }}</h1><p class="muted">Prospect · {{ $prospect->statut }} · {{ $prospect->source ?: 'Provenance non renseignée' }}</p>
@if($errors->any())<div class="crm-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<div class="crm-grid">
<section class="detail-panel"><h2>Coordonnées et qualification</h2>
@can('update',$prospect)
<form method="post" action="{{ route('commercial.prospects.update',$prospect) }}" class="crm-form">@csrf @method('PUT')
<label>Nom<input name="nom" required maxlength="200" value="{{ old('nom',$prospect->nom) }}"></label>
<label>Interlocuteur<input name="contact_nom" maxlength="150" value="{{ old('contact_nom',$prospect->contact_nom) }}"></label>
<label>Téléphone<input name="telephone" maxlength="60" value="{{ old('telephone',$prospect->telephone) }}"></label>
<label>E-mail<input type="email" name="email" maxlength="150" value="{{ old('email',$prospect->email) }}"></label>
<label>Provenance<input name="source" maxlength="100" value="{{ old('source',$prospect->source) }}"></label>
<label>Statut<select name="statut">@foreach(['nouveau'=>'Nouveau','qualifie'=>'Qualifié','inactif'=>'Inactif'] as $valeur=>$libelle)<option value="{{ $valeur }}" @selected(old('statut',$prospect->statut)===$valeur)>{{ $libelle }}</option>@endforeach</select></label>
<label>Notes<textarea name="notes" maxlength="5000">{{ old('notes',$prospect->notes) }}</textarea></label>
<button type="submit">Mettre à jour</button></form>
@else<p>{{ $prospect->contact_nom }} · {{ $prospect->telephone }} · {{ $prospect->email }}</p><p>{{ $prospect->notes }}</p>@endcan
@if($prospect->client_id)<p>Client existant : <a href="{{ route('clients.360',$prospect->client_id) }}">Ouvrir la fiche 360°</a></p>@endif
</section>
<section class="detail-panel"><h2>Créer une opportunité</h2>
@can('create',\App\Models\Opportunite::class)
<form method="post" action="{{ route('commercial.opportunites.store',$prospect) }}" class="crm-form">@csrf
<label>Objet<input name="titre" required maxlength="200" value="{{ old('titre') }}"></label>
<label>Étape<select name="etape"><option value="qualification">Qualification</option><option value="proposition">Proposition</option><option value="negociation">Négociation</option><option value="gagne">Gagnée</option><option value="perdu">Perdue</option></select></label>
<label>Montant estimé HT (Ar)<input type="number" name="montant_estime_ht" min="0" step="0.01" value="{{ old('montant_estime_ht') }}"></label>
<label>Probabilité (%)<input type="number" name="probabilite" min="0" max="100" value="{{ old('probabilite') }}"></label>
<label>Clôture prévue<input type="date" name="cloture_prevue" value="{{ old('cloture_prevue') }}"></label>
<label>Notes<textarea name="notes" maxlength="5000">{{ old('notes') }}</textarea></label>
<button type="submit">Créer l'opportunité</button></form>
@else<p class="muted">Votre accès est en lecture seule.</p>@endcan
</section></div>
<section class="detail-panel"><h2>Opportunités liées au prospect</h2><div class="table-scroll"><table><thead><tr><th>Objet</th><th>Étape</th><th>Montant HT estimé</th><th>Échéance</th></tr></thead><tbody>
@forelse($opportunites as $opportunite)<tr><td><a href="{{ route('commercial.opportunites.show',$opportunite) }}">{{ $opportunite->titre }}</a></td><td>{{ $opportunite->etape }}</td><td class="money">{{ \App\Support\Montant::afficher($opportunite->montant_estime_ht) }}</td><td>{{ $opportunite->cloture_prevue ?: '—' }}</td></tr>
@empty<tr><td colspan="4">Aucune opportunité.</td></tr>@endforelse</tbody></table></div></section>
@endsection
