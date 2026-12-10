@extends('layouts.app')
@section('content')
<h1>Trésorerie — pilotage prévisionnel</h1>
<p>Montants en Ariary (MGA). Les prévisions sont saisies manuellement et ne constituent ni un solde bancaire ni une facture. Aucune écriture comptable n'est produite par ce module.</p>

<h2>Flux prévus par horizon, du jour inclus</h2>
<table>
    <thead><tr><th>Horizon</th><th>Entrées prévues</th><th>Sorties prévues</th><th>Net prévisionnel</th></tr></thead>
    <tbody>
    @foreach([7, 30, 90] as $jours)
        <tr><th>{{ $jours }} jours</th>
            <td>{{ \App\Support\Montant::afficher($horizons[$jours]['entrees']) }}</td>
            <td>{{ \App\Support\Montant::afficher($horizons[$jours]['sorties']) }}</td>
            <td>{{ \App\Support\Montant::afficher($horizons[$jours]['net']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
<p>Ces horizons sont cumulatifs, sans pondération automatique de la fiabilité. Les prévisions annulées et antérieures à aujourd'hui n'y entrent pas.</p>

<h2>Constat V2 et alertes</h2>
<ul>
    <li>Encaissements enregistrés non rejetés sur 30 jours, y compris reçus non déposés : <strong>{{ \App\Support\Montant::afficher($constat['encaissements']) }}</strong></li>
    <li>Dont reçus non déposés : <strong>{{ \App\Support\Montant::afficher($constat['non_deposes']) }}</strong></li>
    <li>Dette fournisseurs déclarative (montant TTC moins cumul payé, sans historique bancaire daté) : <strong>{{ \App\Support\Montant::afficher($constat['dette_fournisseurs']) }}</strong></li>
    <li>Prévisions actives dépassant leur date, à vérifier manuellement : <strong>{{ $constat['previsions_en_retard'] }}</strong></li>
</ul>
<p>Les encaissements « reçus non déposés » ne prouvent pas un crédit bancaire. La dette fournisseurs n'est pas automatiquement incluse dans les sorties prévues afin d'éviter un double comptage.</p>

<h2>Prévisions enregistrées</h2>
<table>
    <thead><tr><th>Référence</th><th>Libellé</th><th>Date prévue</th><th>Sens</th><th>Montant</th><th>Fiabilité</th><th>Statut</th><th>Action</th></tr></thead>
    <tbody>
    @forelse($previsions as $prevision)
        <tr><td>{{ $prevision->reference }}</td><td>{{ $prevision->libelle }}</td>
            <td>{{ $prevision->date_prevue }}</td><td>{{ $prevision->sens }}</td>
            <td>{{ \App\Support\Montant::afficher($prevision->montant_previsionnel) }}</td>
            <td>{{ $prevision->fiabilite }}</td><td>{{ $prevision->statut }}</td>
            <td>
            @can('update', $prevision)
                @if($prevision->statut === 'active')
                    <form method="post" action="{{ route('tresorerie.annuler', $prevision) }}">
                        @csrf @method('PATCH')
                        <button type="submit">Annuler</button>
                    </form>
                @endif
            @endcan
            </td>
        </tr>
    @empty
        <tr><td colspan="8">Aucune prévision enregistrée.</td></tr>
    @endforelse
    </tbody>
</table>
{{ $previsions->links() }}

@can('create', \App\Models\PrevisionTresorerie::class)
<h2>Ajouter une prévision manuelle</h2>
@if($errors->any())
<div role="alert"><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>
@endif
<form method="post" action="{{ route('tresorerie.store') }}">
    @csrf
    <label>Référence unique <input name="reference" maxlength="60" required value="{{ old('reference') }}"></label>
    <label>Libellé <input name="libelle" maxlength="200" required value="{{ old('libelle') }}"></label>
    <label>Flux <select name="sens" required>
        <option value="entree" @selected(old('sens') === 'entree')>Entrée prévue</option>
        <option value="sortie" @selected(old('sens') === 'sortie')>Sortie prévue</option>
    </select></label>
    <label>Date prévue <input type="date" name="date_prevue" required value="{{ old('date_prevue') }}"></label>
    <label>Montant prévu TTC (Ar) <input type="number" min="0.01" step="0.01" name="montant_previsionnel" required value="{{ old('montant_previsionnel') }}"></label>
    <label>Fiabilité <select name="fiabilite" required>
        <option value="confirmee" @selected(old('fiabilite') === 'confirmee')>Confirmée</option>
        <option value="probable" @selected(old('fiabilite') === 'probable')>Probable</option>
        <option value="incertaine" @selected(old('fiabilite') === 'incertaine')>Incertaine</option>
    </select></label>
    <label>Observation <textarea name="observations" maxlength="5000">{{ old('observations') }}</textarea></label>
    <button type="submit">Enregistrer la prévision</button>
</form>
@endcan
@endsection
