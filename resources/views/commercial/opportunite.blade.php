@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<p><a href="{{ route('commercial.prospects.show',$prospect) }}">Retour au prospect : {{ $prospect->nom }}</a></p>
<h1>{{ $opportunite->titre }}</h1><p class="muted">Étape : {{ $opportunite->etape }} · Estimation : {{ \App\Support\Montant::afficher($opportunite->montant_estime_ht) }} HT</p>
<p class="muted">Le pipeline n'impacte pas le CA signé. Les devis et proformas associés sont des lignes V2 existantes, en lecture seule dans cet écran.</p>
@if($errors->any())<div class="crm-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<div class="crm-grid">
<section class="detail-panel"><h2>Suivi de l'affaire</h2>
@can('update',$opportunite)
<form method="post" action="{{ route('commercial.opportunites.update',$opportunite) }}" class="crm-form">@csrf @method('PUT')
<label>Objet<input required name="titre" maxlength="200" value="{{ old('titre',$opportunite->titre) }}"></label>
<label>Étape<select name="etape">@foreach(['qualification'=>'Qualification','proposition'=>'Proposition','negociation'=>'Négociation','gagne'=>'Gagnée','perdu'=>'Perdue'] as $valeur=>$libelle)<option value="{{ $valeur }}" @selected(old('etape',$opportunite->etape)===$valeur)>{{ $libelle }}</option>@endforeach</select></label>
<label>Montant estimé HT (Ar)<input type="number" step="0.01" min="0" name="montant_estime_ht" value="{{ old('montant_estime_ht',$opportunite->montant_estime_ht) }}"></label>
<label>Probabilité (%)<input type="number" min="0" max="100" name="probabilite" value="{{ old('probabilite',$opportunite->probabilite) }}"></label>
<label>Clôture prévue<input type="date" name="cloture_prevue" value="{{ old('cloture_prevue',$opportunite->cloture_prevue) }}"></label>
<label>Devis V2 associé<select name="devis_id"><option value="">Aucun</option>@foreach($devis as $item)<option value="{{ $item->id }}" @selected((string)old('devis_id',$opportunite->devis_id)===(string)$item->id)>{{ $item->date_devis }} · {{ $item->nom }} · {{ $item->etat }}</option>@endforeach</select></label>
<label>Proforma validée V2 associée<select name="proforma_id"><option value="">Aucune</option>@foreach($proformas as $item)<option value="{{ $item->id }}" @selected((string)old('proforma_id',$opportunite->proforma_id)===(string)$item->id)>{{ $item->date_validation }} · {{ $item->numero_proforma ?: 'Proforma #'.$item->id }}</option>@endforeach</select></label>
<label>Notes<textarea name="notes" maxlength="5000">{{ old('notes',$opportunite->notes) }}</textarea></label>
<button type="submit">Mettre à jour l'affaire</button></form>
@else <p>Montant HT estimé : {{ \App\Support\Montant::afficher($opportunite->montant_estime_ht) }}</p><p>{{ $opportunite->notes }}</p> @endcan
</section>
<section class="detail-panel"><h2>Ajouter une activité</h2>
@can('update',$opportunite)
<form method="post" action="{{ route('commercial.activites.store',$opportunite) }}" class="crm-form">@csrf
<label>Type<select name="type">@foreach(['appel'=>'Appel','email'=>'E-mail','visite'=>'Visite','rendez_vous'=>'Rendez-vous','relance'=>'Relance','note'=>'Note'] as $valeur=>$libelle)<option value="{{ $valeur }}">{{ $libelle }}</option>@endforeach</select></label>
<label>Date et heure<input required type="datetime-local" name="date_activite" value="{{ old('date_activite',now()->format('Y-m-d\\TH:i')) }}"></label>
<label>Compte rendu<textarea required name="compte_rendu" maxlength="4000">{{ old('compte_rendu') }}</textarea></label>
<label>Prochaine relance<input type="date" name="prochaine_relance" value="{{ old('prochaine_relance') }}"></label>
<button type="submit">Enregistrer l'activité</button></form>
@else <p class="muted">Votre accès est en lecture seule.</p> @endcan
</section></div>
<section class="detail-panel"><h2>Historique des activités (50 dernières)</h2><div class="table-scroll"><table><thead><tr><th>Date</th><th>Type</th><th>Compte rendu</th><th>Prochaine relance</th></tr></thead><tbody>
@forelse($activites as $activite)<tr><td>{{ $activite->date_activite }}</td><td>{{ $activite->type }}</td><td>{{ $activite->compte_rendu }}</td><td>{{ $activite->prochaine_relance ?: '—' }}</td></tr>
@empty <tr><td colspan="4">Aucune activité enregistrée.</td></tr>@endforelse</tbody></table></div></section>
<section class="detail-panel"><h2>Devis commerciaux</h2>
<p>@if(\App\Support\AccesDevis025::ecrire(auth()->user()))<a href="{{ route('commercial.devis.create', ['opportunite' => $opportunite->id]) }}">Créer un devis pour cette opportunité</a> · @endif<a href="{{ route('commercial.devis.index', ['opportunite_id' => $opportunite->id, 'annee' => '']) }}">Voir les devis de cette opportunité</a></p></section>
@endsection
