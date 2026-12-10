@extends('layouts.app')
@section('title', 'Refacturation interne de gestion')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude023.css') }}">
<main class="r23-page">
    <h1>Refacturation interne de gestion</h1>
    <p class="r23-note">Refacturation de gestion entre sociétés du groupe : ce n’est ni une facture, ni un flux bancaire, ni de la TVA. Elle ne modifie ni les clients, ni les factures, ni le chiffre d’affaires externe. Chaque ligne crée un produit interne chez l’émettrice et une charge interne chez la bénéficiaire ; l’écart de groupe est donc nul. L’indicateur reste un indicateur de gestion, non un résultat certifié.</p>
    @if(session('succes'))<p role="status" class="r23-ok">{{ session('succes') }}</p>@endif
    @if($errors->any())<div role="alert" class="r23-err">@foreach($errors->all() as $e)<p>{{ $e }}</p>@endforeach</div>@endif

    <section class="r23-panel">
        <form method="GET" action="{{ route('refact023.index') }}" class="r23-inline">
            <label for="r23-annee">Année</label>
            <input id="r23-annee" type="number" name="annee" min="2000" max="2100" value="{{ $annee }}" required>
            <button type="submit">Afficher</button>
        </form>
    </section>

    <section class="r23-panel">
        <h2>Synthèse {{ $annee }} par société</h2>
        <div class="r23-scroll"><table class="r23-table">
            <thead><tr><th>Société</th><th>Produits internes (émis)</th><th>Charges internes (reçues)</th><th>Solde</th><th>Indicateur avant</th><th>Indicateur après</th></tr></thead>
            <tbody>
            @forelse($synthese['lignes'] as $l)
                <tr><td>{{ $l['nom'] }} ({{ $l['code'] }})</td>
                    <td>{{ \App\Support\Montant::afficher($l['emis']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['recu']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['solde']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['avant']) }}</td>
                    <td>{{ \App\Support\Montant::afficher($l['apres']) }}</td></tr>
            @empty
                <tr><td colspan="6">Aucune société.</td></tr>
            @endforelse
            </tbody>
            <tfoot><tr><th>Groupe</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['emis']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['recu']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['ecart']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['avant']) }}</th>
                <th>{{ \App\Support\Montant::afficher($synthese['groupe']['apres']) }}</th></tr></tfoot>
        </table></div>
        <p class="r23-note">Contrôle : au niveau groupe, l’écart émis/reçu et la différence entre les indicateurs avant et après doivent être nuls.</p>
    </section>

    @if($peutEcrire)
    <section class="r23-panel">
        <h2>Nouvelle refacturation</h2>
        <form method="POST" action="{{ route('refact023.store') }}" class="r23-form">
            @csrf
            <label>Société émettrice
                <select name="societe_emettrice_id" required>
                    <option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_emettrice_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Société bénéficiaire
                <select name="societe_beneficiaire_id" required>
                    <option value="">—</option>
                    @foreach($societes as $s)<option value="{{ $s->id }}" @selected((int) old('societe_beneficiaire_id') === (int) $s->id)>{{ $s->nom }} ({{ $s->code }})</option>@endforeach
                </select></label>
            <label>Date<input type="date" name="date_refacturation" value="{{ old('date_refacturation', now()->toDateString()) }}" required></label>
            <label>Catégorie
                <select name="categorie" required>
                    @foreach($categories as $code => $libelle)<option value="{{ $code }}" @selected(old('categorie') === $code)>{{ $libelle }}</option>@endforeach
                </select></label>
            <label>Montant HT (MGA)<input type="text" inputmode="decimal" name="montant" value="{{ old('montant') }}" placeholder="150000.00" required></label>
            <label class="r23-wide">Libellé<input type="text" name="libelle" maxlength="200" value="{{ old('libelle') }}" required></label>
            <button type="submit">Enregistrer</button>
        </form>
    </section>
    @endif

    <section class="r23-panel">
        <h2>Détail {{ $annee }}</h2>
        <div class="r23-scroll"><table class="r23-table">
            <thead><tr><th>Référence</th><th>Date</th><th>Émettrice</th><th>Bénéficiaire</th><th>Catégorie</th><th>Libellé</th><th>Montant</th><th>Statut</th>@if($peutEcrire)<th>Action</th>@endif</tr></thead>
            <tbody>
            @forelse($lignes as $r)
                <tr class="{{ $r->statut === 'annulee' ? 'r23-annulee' : '' }}">
                    <td>{{ $r->reference }}</td><td>{{ $r->date_refacturation }}</td>
                    <td>{{ $r->emettrice }}</td><td>{{ $r->beneficiaire }}</td>
                    <td>{{ $categories[$r->categorie] ?? $r->categorie }}</td><td>{{ $r->libelle }}</td>
                    <td>{{ \App\Support\Montant::afficher($r->montant) }}</td>
                    <td>{{ $r->statut === 'active' ? 'Active' : 'Annulée' }}@if($r->motif_annulation)<br><small>{{ $r->motif_annulation }}</small>@endif</td>
                    @if($peutEcrire)
                    <td>@if($r->statut === 'active')
                        <form method="POST" action="{{ route('refact023.annuler', $r->id) }}" class="r23-inline">
                            @csrf @method('PATCH')
                            <input type="hidden" name="annee" value="{{ $annee }}">
                            <input type="text" name="motif" minlength="5" maxlength="200" placeholder="Motif d’annulation" aria-label="Motif d’annulation de {{ $r->reference }}" required>
                            <button type="submit">Annuler</button>
                        </form>@endif</td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="{{ $peutEcrire ? 9 : 8 }}">Aucune refacturation interne sur cette année.</td></tr>
            @endforelse
            </tbody>
        </table></div>
    </section>
</main>
@endsection
