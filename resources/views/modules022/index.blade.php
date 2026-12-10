@extends('layouts.app')
@section('title', 'Modules et habilitations par société')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude022.css') }}">
<main class="m22-page">
    <h1>Modules et habilitations par société</h1>
    <p class="m22-note">Configuration réservée à la direction groupe. Les choix ne donnent jamais de nouveaux droits : ils limitent les permissions existantes. La lecture groupe reste sans écriture.</p>
    <section class="m22-panel">
        <form method="GET" action="{{ route('modules022.index') }}">
            <label for="m22-societe">Société à configurer</label>
            <select id="m22-societe" name="societe" required>
                @foreach($societes as $item)
                    <option value="{{ $item->id }}" @selected((int)$societe === (int)$item->id)>{{ $item->nom }} ({{ $item->code }}){{ $item->actif ? '' : ' — inactive' }}</option>
                @endforeach
            </select>
            <button type="submit">Afficher</button>
        </form>
    </section>
    @if(session('succes'))<p role="status" class="m22-note">{{ session('succes') }}</p>@endif
    <section class="m22-panel">
        <h2>Modules disponibles</h2>
        <p class="m22-note">La désactivation bloque les pages et actions du module pour cette société, y compris les URLs directes. Les données existantes restent conservées.</p>
        <div class="m22-grid">
            @foreach($catalogue as $code => $libelle)
                @php $actif = !array_key_exists($code, $modulesActifs) || (bool)$modulesActifs[$code]; @endphp
                <div class="m22-row"><strong>{{ $libelle }}</strong>
                    <form method="POST" action="{{ route('modules022.module') }}">
                        @csrf
                        <input type="hidden" name="societe_id" value="{{ $societe }}">
                        <input type="hidden" name="module" value="{{ $code }}">
                        <select name="actif" aria-label="État du module {{ $libelle }}">
                            <option value="1" @selected($actif)>Activé</option>
                            <option value="0" @selected(!$actif)>Désactivé</option>
                        </select>
                        <button type="submit">Enregistrer</button>
                    </form>
                </div>
            @endforeach
        </div>
    </section>
    <section class="m22-panel">
        <h2>Restrictions par rôle</h2>
        <p class="m22-note"><strong>Héritage</strong> : droits historiques de Fortitude ; <strong>Lecture seule</strong> : bloque toute écriture dans ce module ; <strong>Bloqué</strong> : interdit lecture et écriture. Un utilisateur possédant plusieurs rôles conserve l'accès le plus favorable parmi ses rôles. L'administration Holding conserve ses droits de gestion.</p>
        @foreach($catalogue as $code => $libelle)
            <details>
                <summary>{{ $libelle }}</summary>
                <table class="m22-table"><thead><tr><th>Rôle local</th><th>Module</th><th>Restriction</th></tr></thead><tbody>
                    @foreach($roles as $role)
                        @php $restriction = $restrictions->get($code.'|'.$role)?->restriction ?? 'heritage'; @endphp
                        <tr>
                            <td>{{ ucfirst($role) }}</td><td>{{ $libelle }}</td>
                            <td><form method="POST" action="{{ route('modules022.restriction') }}">
                                @csrf
                                <input type="hidden" name="societe_id" value="{{ $societe }}">
                                <input type="hidden" name="module" value="{{ $code }}">
                                <input type="hidden" name="role" value="{{ $role }}">
                                <select name="restriction" aria-label="Restriction {{ $role }} — {{ $libelle }}">
                                    <option value="heritage" @selected($restriction === 'heritage')>Héritage</option>
                                    <option value="lecture" @selected($restriction === 'lecture')>Lecture seule</option>
                                    <option value="bloque" @selected($restriction === 'bloque')>Bloqué</option>
                                </select>
                                <button type="submit">Enregistrer</button>
                            </form></td>
                        </tr>
                    @endforeach
                </tbody></table>
            </details>
        @endforeach
    </section>
</main>
@endsection
