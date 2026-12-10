@extends('layouts.app')
@section('title', 'Postes de garde')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Postes de garde</h1>
        <p class="x28-actions">@if($peutGerer)<a class="x28-bouton" href="{{ route('operations.garde.postes.create') }}">Nouveau poste</a>@endif <a class="x28-bouton" href="{{ route('operations.garde.index') }}">Gardiennage</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <form method="GET" action="{{ route('operations.garde.postes') }}" class="x28-filtres">
            <label>Client<select name="client_id"><option value="">Tous</option>@foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) ($filtres['client_id'] ?? 0) === (int) $c->id)>{{ $c->nom }}</option>@endforeach</select></label>
            <label>État<select name="actif"><option value="">Tous</option><option value="1" @selected(($filtres['actif'] ?? '') === '1')>Actifs</option><option value="0" @selected(($filtres['actif'] ?? '') === '0')>Désactivés</option></select></label>
            <label>Recherche<input type="search" name="q" maxlength="60" value="{{ $filtres['q'] ?? '' }}"></label>
            <button type="submit">Filtrer</button>
        </form>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Poste</th><th>Client · site</th><th>Type</th><th>Effectif</th><th>Vacations à venir</th><th>État</th>@if($peutGerer)<th>Actions</th>@endif</tr></thead>
            <tbody>
            @forelse($postes as $p)
                <tr>
                    <td>{{ $p->nom }}@if($p->consignes)<br><small>{{ \Illuminate\Support\Str::limit($p->consignes, 90) }}</small>@endif</td>
                    <td>{{ $p->client_nom }}@if($p->site_nom) · {{ $p->site_nom }}@endif</td><td>{{ $types[$p->type] }}</td><td>{{ $p->effectif_requis }}</td><td>{{ $p->vacations_a_venir }}</td>
                    <td>{{ $p->actif ? 'Actif' : 'Désactivé' }}</td>
                    @if($peutGerer)
                    <td class="x28-actions"><a href="{{ route('operations.garde.postes.edit', $p->id) }}">Modifier</a>
                        <form method="POST" action="{{ route('operations.garde.postes.bascule', $p->id) }}" class="x28-inline">@csrf<input type="hidden" name="actif" value="{{ $p->actif ? 0 : 1 }}"><button type="submit">{{ $p->actif ? 'Désactiver' : 'Réactiver' }}</button></form></td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutGerer ? 7 : 6 }}">Aucun poste de garde.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        {{ $postes->links() }}
    </section>
</main>
@endsection
