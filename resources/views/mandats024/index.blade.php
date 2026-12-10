@extends('layouts.app')
@section('title', 'Mandats de service')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude024.css') }}">
<main class="m24-page">
    <h1>Mandats de service entre sociétés</h1>
    <p class="m24-note">Un mandat dit : la société prestataire rend un service à la société cliente. Les collaborateurs de la prestataire (société d’appartenance renseignée) reçoivent alors, chez la cliente, le même rôle que celui qu’ils détiennent directement chez la prestataire, limité aux modules du service. Aucun mandat ne donne la direction, le stock ni la lecture générale, et un mandat ne se propage jamais de société en société. Les rôles de direction ne sont pas couverts : attribuez explicitement le rôle de fonction (par exemple comptable) aux responsables concernés.</p>
    @if(session('succes'))<p role="status" class="m24-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="m24-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    @if(! $installe)
        <p role="alert" class="m24-err">La migration 024 n’est pas appliquée : exécutez <code>php artisan migrate</code>.</p>
    @else

    <section class="m24-panel">
        <h2>Catalogue des services</h2>
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Service</th><th>Rôles donnés</th><th>Modules accessibles</th></tr></thead>
            <tbody>
            @foreach($services as $code => $s)
                <tr><td>{{ $s['libelle'] }}</td><td>{{ implode(', ', $s['roles']) }}</td>
                    <td>@foreach($s['modules'] as $module => $niveau){{ $modules[$module] ?? $module }} ({{ $niveau === 'lecture' ? 'lecture' : 'écriture' }})@if(! $loop->last) · @endif @endforeach</td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="m24-panel">
        <h2>Mandats</h2>
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Prestataire</th><th>Cliente</th><th>Service</th><th>Accès dérivés</th><th>Statut</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($mandats as $m)
                <tr class="{{ $m->actif ? '' : 'm24-revoque' }}">
                    <td>{{ $m->prestataire }}</td><td>{{ $m->cliente }}</td>
                    <td>{{ $services[$m->service]['libelle'] ?? $m->service }}</td>
                    <td>{{ $m->acces }}</td>
                    <td>{{ $m->actif ? 'Actif' : 'Révoqué' }}@if($m->motif_revocation)<br><small>{{ $m->motif_revocation }}</small>@endif</td>
                    @if($peutEcrire)
                    <td>@if($m->actif)
                        <form method="POST" action="{{ route('mandats024.revoquer', $m->id) }}" class="m24-inline">
                            @csrf @method('PATCH')
                            <input type="text" name="motif" minlength="5" maxlength="200" placeholder="Motif de révocation" aria-label="Motif de révocation du mandat {{ $m->id }}" required>
                            <button type="submit">Révoquer</button>
                        </form>@endif</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 6 : 5 }}">Aucun mandat.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>

    @if($peutEcrire)
    <section class="m24-panel">
        <h2>Nouveau mandat</h2>
        <form method="POST" action="{{ route('mandats024.store') }}" class="m24-form">
            @csrf
            <label>Société prestataire
                <select name="societe_prestataire_id" required><option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_prestataire_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Société cliente
                <select name="societe_cliente_id" required><option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_cliente_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Service
                <select name="service" required>
                    @foreach($services as $code => $s)<option value="{{ $code }}" @selected(old('service') === $code)>{{ $s['libelle'] }}</option>@endforeach
                </select></label>
            <button type="submit">Créer le mandat</button>
        </form>
    </section>

    <section class="m24-panel">
        <h2>Société d’appartenance des collaborateurs</h2>
        <p class="m24-note">Seuls les collaborateurs dont la société d’appartenance est la prestataire reçoivent des accès dérivés.</p>
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Collaborateur</th><th>E-mail</th><th>Société d’appartenance</th></tr></thead>
            <tbody>
            @foreach($collaborateurs as $u)
                <tr><td>{{ $u->nom }}</td><td>{{ $u->email }}</td>
                    <td><form method="POST" action="{{ route('mandats024.appartenance', $u->id) }}" class="m24-inline">
                        @csrf @method('PATCH')
                        <select name="societe_id" aria-label="Société d’appartenance de {{ $u->nom }}">
                            <option value="">Aucune</option>
                            @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) $u->societe_appartenance_id === (int) $s->id)>{{ $s->nom }}</option>@endforeach
                        </select>
                        <button type="submit">Enregistrer</button>
                    </form></td></tr>
            @endforeach
            </tbody>
        </table></div>
    </section>

    <section class="m24-panel">
        <h2>Accès dérivés effectifs</h2>
        @if($ecarts > 0)
        <p role="alert" class="m24-err">{{ $ecarts }} écart(s) détecté(s) entre les accès attendus et ceux en base.
            <form method="POST" action="{{ route('mandats024.synchroniser') }}" class="m24-inline">@csrf<button type="submit">Resynchroniser</button></form></p>
        @endif
        <div class="m24-scroll"><table class="m24-table">
            <thead><tr><th>Collaborateur</th><th>Société d’origine</th><th>Société d’accueil</th><th>Rôle</th><th>Service</th></tr></thead>
            <tbody>
            @forelse($derives as $d)
                <tr><td>{{ $d->utilisateur }}</td><td>{{ $d->prestataire }}</td><td>{{ $d->cliente }}</td>
                    <td>{{ $d->role }}</td><td>{{ $services[$d->service]['libelle'] ?? $d->service }}</td></tr>
            @empty
                <tr><td colspan="5">Aucun accès dérivé.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
    @endif
    @endif
</main>
@endsection
