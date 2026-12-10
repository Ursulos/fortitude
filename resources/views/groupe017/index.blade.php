@extends('layouts.app')
@section('content')
<div class="page-heading">
  <div><h1>Gouvernance du groupe</h1><p class="muted">Inventaire des sociétés, déploiement progressif et habilitations locales.</p></div>
  <a class="button-link" href="{{ route('holding.index') }}">Vue Holding</a>
</div>
<div class="detail-panel" style="max-width:none">
  <p><strong>Lecture prudente :</strong> ces chiffres comptent des enregistrements par société, sans sommer ni fusionner les soldes entre entités.</p>
  <p>Une société nouvellement créée reste <strong>inactive</strong>. Son activation, la validation des paramètres fiscaux et la reprise des données exigent une recette distincte.</p>
</div>
<div class="table-scroll">
<table>
<thead><tr><th>Code</th><th>Société</th><th>État</th><th>Clients</th><th>Devis</th><th>Proformas</th><th>Factures</th><th>Contrats</th><th>Tickets</th><th>Rôles locaux</th></tr></thead>
<tbody>
@forelse($societes as $societe)
<tr>
  <td>{{ $societe->code }}</td>
  <td>{{ $societe->nom }}</td>
  <td>{{ $societe->actif ? 'Active' : 'Inactive / à valider' }}</td>
  <td>{{ $comptages[$societe->id]['clients'] }}</td>
  <td>{{ $comptages[$societe->id]['devis'] }}</td>
  <td>{{ $comptages[$societe->id]['proformas'] }}</td>
  <td>{{ $comptages[$societe->id]['factures'] }}</td>
  <td>{{ $comptages[$societe->id]['contrats_clients'] }}</td>
  <td>{{ $comptages[$societe->id]['tickets_services'] }}</td>
  <td>{{ $comptages[$societe->id]['habilitations'] }}</td>
</tr>
@empty
<tr><td colspan="10">Aucune société enregistrée.</td></tr>
@endforelse
</tbody>
</table>
</div>
@if($peutAdministrer)
<section class="detail-panel" style="max-width:none">
<h2>Préparer une nouvelle société</h2>
<p class="muted">Création inactive uniquement : aucun accès aux opérations avant vérification métier et validation de l'activation.</p>
<form method="post" action="{{ route('groupe017.societes.store') }}" class="form-panel">
@csrf
<div class="field-grid">
  <div class="field"><label for="g017-code">Code unique</label><input id="g017-code" name="code" required maxlength="20" value="{{ old('code') }}" placeholder="EXEMPLE_SOC"></div>
  <div class="field"><label for="g017-nom">Nom de la société</label><input id="g017-nom" name="nom" required maxlength="100" value="{{ old('nom') }}"></div>
</div>
<label><input type="checkbox" name="confirmation_inactive" value="1" required> Je confirme que cette société restera inactive jusqu'à sa validation métier.</label>
<button class="primary" type="submit">Créer la société inactive</button>
</form>
</section>
<section class="detail-panel" style="max-width:none">
<h2>Attribuer un rôle local</h2>
<p class="muted">Réservé à la direction groupe. N'attribue jamais un accès groupe « lecture » ou « complet » et ne crée pas d'utilisateur.</p>
<form method="post" action="{{ route('groupe017.habilitations.store') }}" class="form-panel">
@csrf
<div class="field-grid">
<div class="field"><label for="g017-societe">Société</label><select id="g017-societe" name="societe_id" required>
@foreach($societes as $societe)<option value="{{ $societe->id }}">{{ $societe->code }} — {{ $societe->nom }}{{ $societe->actif ? '' : ' (inactive)' }}</option>@endforeach
</select></div>
<div class="field"><label for="g017-user">Utilisateur actif</label><select id="g017-user" name="user_id" required>
@foreach($utilisateurs as $personne)<option value="{{ $personne->id }}">{{ $personne->nom }} ({{ $personne->email }})</option>@endforeach
</select></div>
<div class="field"><label for="g017-role">Rôle local</label><select id="g017-role" name="role" required>
@foreach(['direction','comptable','recouvrement','commercial','stock','lecteur','juridique','intervenant'] as $role)<option value="{{ $role }}">{{ ucfirst($role) }}</option>@endforeach
</select></div>
</div>
<button class="primary" type="submit">Attribuer et auditer</button>
</form>
</section>
<section class="detail-panel" style="max-width:none">
<h2>Habilitations existantes</h2>
<p class="muted">La révocation du dernier directeur local actif d'une société active est bloquée.</p>
<div class="table-scroll"><table>
<thead><tr><th>Société</th><th>Utilisateur</th><th>Rôle</th><th>Action</th></tr></thead><tbody>
@forelse($habilitations as $hab)
<tr><td>{{ $hab->societe }}</td><td>{{ $hab->utilisateur }}</td><td>{{ $hab->role }}</td><td>
<form method="post" action="{{ route('groupe017.habilitations.destroy') }}" onsubmit="return confirm('Révoquer ce rôle local ?')">
@csrf @method('DELETE')
<input type="hidden" name="societe_id" value="{{ $hab->societe_id }}">
<input type="hidden" name="user_id" value="{{ $hab->user_id }}">
<input type="hidden" name="role" value="{{ $hab->role }}">
<button type="submit">Révoquer</button>
</form></td></tr>
@empty<tr><td colspan="4">Aucune habilitation locale.</td></tr>@endforelse
</tbody></table></div>
</section>
@endif
@if($errors->any())
<div class="detail-panel" role="alert"><strong>Action non effectuée :</strong><ul>
@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach
</ul></div>
@endif
@endsection
