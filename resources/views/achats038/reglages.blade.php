@extends('layouts.app')
@section('title', 'Réglages des achats')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Réglages des achats</h1><p class="x28-actions"><a class="x28-bouton" href="{{ route('achats.index') }}">Demandes d’achat</a></p></div>
    @if(session('succes'))<p role="status" class="x28-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="x28-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif
    <section class="x28-panel">
        <h2>Approbation automatique et validité</h2>
        <form method="POST" action="{{ route('achats.reglages.parametres') }}" class="x28-bloc">@csrf
            <label>Approuver automatiquement les demandes jusqu’à (MGA, 0 = jamais)<input type="text" name="seuil_approbation_auto" inputmode="decimal" value="{{ old('seuil_approbation_auto', (int) $parametres['seuil_approbation_auto']) }}" required></label>
            <label>Durée de validité d’une autorisation (jours)<input type="number" name="validite_jours" min="1" max="60" value="{{ old('validite_jours', $parametres['validite_jours']) }}" required></label>
            <p class="x28-note">Une autorisation non utilisée dans ce délai expire : le demandeur doit refaire une demande. Les approbations automatiques sont tracées.</p>
            <p><button type="submit" class="x28-bouton">Enregistrer</button></p>
        </form>
    </section>
    <section class="x28-panel">
        <h2>Demandeurs (coursiers, responsables d’agence)</h2>
        <p class="x28-note">Un demandeur ne voit que les demandes d’achat : aucune autre page de l’application. Pour en créer un : le compte est créé par la direction groupe avec le seul rôle « lecteur » dans cette société, puis ajouté ici.</p>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Nom</th><th>E-mail</th><th>Agence</th><th>État</th><th>Modifier</th></tr></thead>
            <tbody>
            @forelse($demandeurs as $d)
                <tr><td>{{ $d->nom }}</td><td>{{ $d->email }}</td><td>{{ $d->agence_nom ?? '—' }}</td><td>{{ $d->actif ? 'Actif' : 'Désactivé' }}@if(! $d->compte_actif) · compte désactivé @endif</td>
                    <td><form method="POST" action="{{ route('achats.reglages.demandeurs.changer', $d->id) }}" class="x28-inline">@csrf
                        <select name="agence_id" aria-label="Agence"><option value="">—</option>@foreach($agences as $a)<option value="{{ $a->id }}" @selected($d->agence_code === $a->code)>{{ $a->nom }}</option>@endforeach</select>
                        <select name="actif" aria-label="État"><option value="1" @selected($d->actif)>Actif</option><option value="0" @selected(! $d->actif)>Désactivé</option></select>
                        <button type="submit">Enregistrer</button></form></td></tr>
            @empty
                <tr><td colspan="5">Aucun demandeur.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <form method="POST" action="{{ route('achats.reglages.demandeurs') }}" class="x28-bloc">@csrf
            <label>Compte à ajouter<select name="user_id" required><option value="">—</option>@foreach($eligibles as $u)<option value="{{ $u->id }}">{{ $u->nom }} — {{ $u->email }}</option>@endforeach</select></label>
            <label>Agence<select name="agence_id"><option value="">—</option>@foreach($agences as $a)<option value="{{ $a->id }}">{{ $a->nom }}</option>@endforeach</select></label>
            <p><button type="submit" class="x28-bouton">Ajouter comme demandeur</button></p>
        </form>
    </section>
</main>
@endsection
