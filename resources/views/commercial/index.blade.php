@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="/css/commercial013.css">
<div class="page-heading"><div><h1>Gestion commerciale</h1><p class="muted">Prospection, pipeline, devis et proformas validées · Société active</p></div></div>
@if($errors->any())<div class="crm-error" role="alert"><strong>Vérifiez les champs :</strong><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
<div class="crm-stats">
    <div><small>Prospects</small><strong>{{ $prospects->total() }}</strong></div>
    <div><small>Devis en cours</small><strong>{{ $devisParEtat['en_cours'] ?? 0 }}</strong></div>
    <div><small>En attente de retour</small><strong>{{ $devisParEtat['en_attente_retour_client'] ?? 0 }}</strong></div>
    <div><small>Devis validés</small><strong>{{ $devisParEtat['valide'] ?? 0 }}</strong></div>
    <div><small>Proformas validées</small><strong>{{ $proformasValidees }}</strong></div>
</div>
<section class="detail-panel"><h2>Pipeline des opportunités</h2>
<p class="muted">« Gagnée » est une étape commerciale ; seule une ligne dans « Proformas validées » fait foi pour le reporting V2.</p>
<div class="crm-kanban">
@foreach(['qualification'=>'Qualification','proposition'=>'Proposition','negociation'=>'Négociation','gagne'=>'Gagnée','perdu'=>'Perdue'] as $code=>$titre)
<div class="crm-column"><h3>{{ $titre }} <span>{{ $pipeline->where('etape',$code)->count() }}</span></h3>
@forelse($pipeline->where('etape',$code) as $opportunite)
<a href="{{ route('commercial.opportunites.show',$opportunite) }}" class="crm-deal"><strong>{{ $opportunite->titre }}</strong><small>{{ \App\Support\Montant::afficher($opportunite->montant_estime_ht) }} HT estimé</small></a>
@empty <p class="muted">Aucune opportunité</p> @endforelse
</div>
@endforeach
</div></section>
<div class="crm-grid">
<section class="detail-panel"><h2>Prospects</h2><div class="table-scroll"><table><thead><tr><th>Prospect</th><th>Statut</th><th>Contact</th></tr></thead><tbody>
@forelse($prospects as $prospect)<tr><td><a href="{{ route('commercial.prospects.show',$prospect) }}">{{ $prospect->nom }}</a></td><td>{{ $prospect->statut }}</td><td>{{ $prospect->contact_nom ?: '—' }}</td></tr>
@empty<tr><td colspan="3">Aucun prospect.</td></tr>@endforelse</tbody></table></div>{{ $prospects->links() }}</section>
<section class="detail-panel"><h2>Ajouter un prospect</h2>
@can('create', \App\Models\Prospect::class)
<form method="post" action="{{ route('commercial.prospects.store') }}" class="crm-form">@csrf
<label>Nom / entreprise<input required maxlength="200" name="nom" value="{{ old('nom') }}"></label>
<label>Interlocuteur<input maxlength="150" name="contact_nom" value="{{ old('contact_nom') }}"></label>
<label>Téléphone<input maxlength="60" name="telephone" value="{{ old('telephone') }}"></label>
<label>E-mail<input type="email" maxlength="150" name="email" value="{{ old('email') }}"></label>
<label>Provenance<input maxlength="100" name="source" value="{{ old('source') }}"></label>
<label>Statut<select name="statut"><option value="nouveau">Nouveau</option><option value="qualifie">Qualifié</option><option value="inactif">Inactif</option></select></label>
<label>Notes<textarea name="notes" maxlength="5000"></textarea></label>
<button type="submit">Enregistrer le prospect</button></form>
@else<p class="muted">Votre accès est en lecture seule.</p>@endcan
</section></div>
<div class="crm-grid">
<section class="detail-panel"><h2>Devis V2 — Derniers 30</h2><div class="table-scroll"><table><thead><tr><th>Date</th><th>Nom</th><th>Statut</th><th>Montant HT</th></tr></thead><tbody>
@forelse($devis as $devi)<tr><td>{{ $devi->date_devis }}</td><td>{{ $devi->nom }}</td><td>{{ str_replace('_',' ',$devi->etat) }}</td><td class="money">{{ \App\Support\Montant::afficher($devi->montant_ht) }}</td></tr>
@empty<tr><td colspan="4">Aucun devis.</td></tr>@endforelse</tbody></table></div></section>
<section class="detail-panel"><h2>Proformas validées V2 — Dernières 30</h2><div class="table-scroll"><table><thead><tr><th>Validation</th><th>Numéro</th><th>Vente HT</th><th>Location HT</th></tr></thead><tbody>
@forelse($proformas as $proforma)<tr><td>{{ $proforma->date_validation }}</td><td>{{ $proforma->numero_proforma ?: '—' }}</td><td class="money">{{ \App\Support\Montant::afficher($proforma->vente_ht) }}</td><td class="money">{{ \App\Support\Montant::afficher($proforma->location_ht) }}</td></tr>
@empty<tr><td colspan="4">Aucune proforma validée.</td></tr>@endforelse</tbody></table></div></section>
</div>
@endsection
