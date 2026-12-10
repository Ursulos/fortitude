@extends('layouts.app')
@section('content')
    <div class="page-heading">
        <div>
            <h1>Agences</h1>
            <p class="muted">Agences internes de la société active. Un site client est distinct d'une agence.</p>
        </div>
        <a class="button-link" href="{{ route('clients.index') }}">Retour aux clients</a>
    </div>
    @if($errors->any())
        <div class="field-error" role="alert"><strong>Veuillez corriger les erreurs :</strong>
            <ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul>
        </div>
    @endif
    @if($peutAdministrer)
        <details class="form-panel ft-accordion-020h" @if($errors->any()) open @endif>
            <summary class="ft-accordion-summary-020h">Créer une agence</summary>
            <div class="ft-accordion-body-020h"><form method="post" action="{{ route('agences019.store') }}">
                @csrf
                <div class="field-grid">
                    <div class="field"><label for="creation_code">Code agence *</label>
                        <input id="creation_code" name="code" maxlength="10" value="{{ old('code') }}" required>
                        @error('code')<small class="field-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="field"><label for="creation_nom">Nom de l'agence *</label>
                        <input id="creation_nom" name="nom" maxlength="100" value="{{ old('nom') }}" required>
                        @error('nom')<small class="field-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="field"><label for="creation_actif">Statut</label>
                        <select id="creation_actif" name="actif"><option value="1">Active</option><option value="0">Inactive</option></select>
                    </div>
                </div>
                <button type="submit" class="primary">Créer l'agence</button>
            </form></div>
        </details>
    @endif
    <div class="table-scroll">
        <table>
            <thead><tr><th>Code</th><th>Agence</th><th>Clients rattachés</th><th>Statut</th><th>Gestion</th></tr></thead>
            <tbody>
            @forelse($agences as $agence)
                <tr>
                    <td>{{ $agence->code }}</td>
                    <td>{{ $agence->nom ?: 'Sans libellé' }}</td>
                    <td><a href="{{ route('clients.index', ['agence_id' => $agence->id]) }}">{{ $agence->nombre_clients }}</a></td>
                    <td>{{ $agence->actif ? 'Active' : 'Inactive' }}</td>
                    <td>
                        @if($peutAdministrer)
                            <details class="agence-edit-019">
                                <summary>Modifier</summary>
                                <form method="post" action="{{ route('agences019.update', $agence->id) }}" class="agence-form-019">
                                    @csrf
                                    @method('PUT')
                                    <label>Code<input name="code" required maxlength="10" value="{{ $agence->code }}"></label>
                                    <label>Nom<input name="nom" required maxlength="100" value="{{ $agence->nom }}"></label>
                                    <label>Statut<select name="actif">
                                        <option value="1" @selected($agence->actif)>Active</option>
                                        <option value="0" @selected(! $agence->actif)>Inactive</option>
                                    </select></label>
                                    <button type="submit">Enregistrer</button>
                                </form>
                            </details>
                        @else
                            <span class="muted">Consultation seule</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5">Aucune agence pour cette société.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="muted">La désactivation d'une agence utilisée par des clients est bloquée. Réaffectez d'abord les clients concernés.</p>
@endsection
