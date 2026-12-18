@extends('layouts.app')
@section('title', 'Utilisateurs du groupe')
@section('content')
<div class="page-heading">
  <div><h1>Utilisateurs du groupe</h1><p class="muted">Création des comptes, activation, réinitialisation de mot de passe. Les rôles par société se règlent dans « Gouvernance groupe ».</p></div>
  <a class="button-link" href="{{ route('groupe017.index') }}">Gouvernance groupe</a>
</div>
@if($errors->any())<div role="alert" class="flash-error">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
@if(session('mot_de_passe_temporaire'))
<section class="detail-panel" style="max-width:none" role="status">
  <h2>Mot de passe temporaire</h2>
  <p>Compte : <strong>{{ session('mot_de_passe_temporaire')['email'] }}</strong></p>
  <p>Mot de passe : <code style="font-size:1.2em;user-select:all">{{ session('mot_de_passe_temporaire')['mot_de_passe'] }}</code></p>
  <p class="muted">Ce mot de passe n'est affiché qu'une seule fois. La personne devra le changer dès sa première connexion. Transmettez-le de vive voix ou par un canal sûr, jamais par e-mail en clair avec l'adresse du compte.</p>
</section>
@endif
<div class="table-scroll">
<table>
<thead><tr><th>Nom</th><th>E-mail</th><th>Appartenance</th><th>Accès groupe</th><th>Rôles locaux directs</th><th>Double authentification</th><th>État</th><th>Actions</th></tr></thead>
<tbody>
@forelse($utilisateurs as $u)
<tr>
  <td>{{ $u->nom }}</td>
  <td>{{ $u->email }}</td>
  <td>{{ $u->appartenance ?? '—' }}</td>
  <td>{{ $u->acces_groupe }}</td>
  <td>@forelse(($roles[$u->id] ?? collect()) as $r){{ $r->code }} : {{ $r->role }}@if(! $loop->last) · @endif @empty — @endforelse</td>
  <td>{{ $u->mfa_confirme ? 'Configurée' : 'Non configurée' }}</td>
  <td>{{ $u->actif ? 'Actif' : 'Désactivé' }}@if($u->doit_changer_mot_de_passe) · mot de passe temporaire @endif</td>
  <td>
    @if((int) $u->id !== (int) auth()->id())
    <form method="post" action="{{ route('groupe032.utilisateurs.etat', $u->id) }}" style="display:inline">@csrf
      <input type="hidden" name="actif" value="{{ $u->actif ? 0 : 1 }}">
      <button type="submit">{{ $u->actif ? 'Désactiver' : 'Réactiver' }}</button>
    </form>
    @if($u->actif)
    <form method="post" action="{{ route('groupe032.utilisateurs.reinitialiser', $u->id) }}" style="display:inline" onsubmit="return confirm('Réinitialiser le mot de passe de {{ e($u->nom) }} ?')">@csrf
      <button type="submit">Réinitialiser le mot de passe</button>
    </form>
    @endif
    @else Vous @endif
  </td>
</tr>
@empty
<tr><td colspan="8">Aucun utilisateur.</td></tr>
@endforelse
</tbody>
</table>
</div>
<section class="detail-panel" style="max-width:none">
<h2>Créer un compte</h2>
<p class="muted">Le compte est créé sans accès groupe. Un mot de passe temporaire est généré ; la personne devra le changer à sa première connexion. Les rôles « direction » et « comptable » (et tout accès par mandat) exigent ensuite la double authentification.</p>
<form method="post" action="{{ route('groupe032.utilisateurs.store') }}" class="form-panel">
@csrf
<div class="field-grid">
  <div class="field"><label for="g032-nom">Nom complet</label><input id="g032-nom" name="nom" required maxlength="100" value="{{ old('nom') }}"></div>
  <div class="field"><label for="g032-email">Adresse e-mail (identifiant)</label><input id="g032-email" name="email" type="email" required maxlength="150" value="{{ old('email') }}"></div>
  <div class="field"><label for="g032-app">Société d'appartenance</label><select id="g032-app" name="societe_appartenance_id"><option value="">—</option>
    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((string) old('societe_appartenance_id') === (string) $s->id)>{{ $s->code }} — {{ $s->nom }}</option>@endforeach
  </select></div>
  <div class="field"><label for="g032-soc">Rôle local : société (facultatif)</label><select id="g032-soc" name="societe_id"><option value="">—</option>
    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((string) old('societe_id') === (string) $s->id)>{{ $s->code }} — {{ $s->nom }}{{ $s->actif ? '' : ' (inactive)' }}</option>@endforeach
  </select></div>
  <div class="field"><label for="g032-role">Rôle local : rôle</label><select id="g032-role" name="role"><option value="">—</option>
    @foreach($rolesDisponibles as $r)<option value="{{ $r }}" @selected(old('role') === $r)>{{ $r }}</option>@endforeach
  </select></div>
</div>
<button class="primary" type="submit">Créer le compte</button>
</form>
</section>
@endsection
