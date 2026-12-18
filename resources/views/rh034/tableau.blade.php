@extends('layouts.app')
@section('title', 'Ressources humaines')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude028.css') }}">
<link rel="stylesheet" href="{{ asset('css/fortitude030.css') }}">
<main class="x28-page">
    <div class="x28-entete"><h1>Ressources humaines</h1>
        <p class="x28-actions"><a class="x28-bouton" href="{{ route('rh.salaries') }}">Dossiers du personnel</a> <a class="x28-bouton" href="{{ route('rh.conges') }}">Congés</a></p></div>
    <p class="x28-note">Dossiers minimaux : ni salaire, ni pièce d’identité, ni donnée de santé ou de famille. Accès réservé à la direction et au service RH (rôle juridique) de la société.</p>
    <section class="x28-panel">
        <h2>Effectif</h2>
        <div class="x28-kpis">
            <div><span>Effectif actif</span><strong>{{ $t['effectif'] }}</strong></div>
            @foreach($types as $k => $l)<div><span>{{ $l }}</span><strong>{{ $t['par_contrat'][$k] ?? 0 }}</strong></div>@endforeach
            <div><span>En congé aujourd’hui</span><strong>{{ $t['en_conge'] }}</strong></div>
            <div><span>Demandes de congé en attente</span><strong class="{{ $t['demandes_attente'] > 0 ? 'x30-note-alerte' : '' }}">{{ $t['demandes_attente'] }}</strong><small><a href="{{ route('rh.conges', ['statut' => 'demande']) }}">traiter</a></small></div>
            <div><span>Contrats à échéance (30 jours)</span><strong class="{{ $t['echeances'] > 0 ? 'x30-alerte' : '' }}">{{ $t['echeances'] }}</strong></div>
            <div><span>Entrées ce mois</span><strong>{{ $t['entrees_mois'] }}</strong></div>
            <div><span>Sorties ce mois</span><strong>{{ $t['sorties_mois'] }}</strong></div>
        </div>
    </section>
    <section class="x28-panel">
        <h2>Contrats arrivant à échéance</h2>
        <div class="x28-scroll"><table class="x28-table">
            <thead><tr><th>Matricule</th><th>Salarié</th><th>Fonction</th><th>Contrat</th><th>Fin</th></tr></thead>
            <tbody>
            @forelse($echeances as $e)
                <tr><td>{{ $e->matricule }}</td><td>{{ $e->prenom }} {{ $e->nom }}</td><td>{{ $e->fonction }}</td><td>{{ $types[$e->type_contrat] ?? $e->type_contrat }}</td>
                    <td class="{{ (string) $e->date_fin_contrat < $aujourdhui ? 'x30-alerte' : 'x30-note-alerte' }}">{{ \Illuminate\Support\Carbon::parse($e->date_fin_contrat)->format('d/m/Y') }}@if((string) $e->date_fin_contrat < $aujourdhui) (échu)@endif</td></tr>
            @empty
                <tr><td colspan="5">Aucune échéance dans les 30 prochains jours.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
