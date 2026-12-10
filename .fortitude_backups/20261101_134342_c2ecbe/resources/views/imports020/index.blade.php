@extends('layouts.app')
@section('content')
<section class="import020">
    <div class="page-heading"><div><p class="import020-eyebrow">Administration · Imports</p><h1>Centre d'importation</h1><p class="muted">Importez des données dans la société active avec correspondance des colonnes et validation préalable.</p></div></div>
    @if($errors->any())<div class="field-error" role="alert"><strong>Opération non effectuée.</strong><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
    <div class="import020-grid">
        <section class="import020-panel">
            <h2>Nouveau lot</h2>
            <p class="muted">Fichier CSV UTF-8, exportable depuis Excel. Taille maximale : 2 Mo, 500 lignes.</p>
            @if($clients || $finance)
            <form method="post" action="{{ route('imports020.charger') }}" enctype="multipart/form-data">
                @csrf
                <div class="field"><label for="type">Nature des données</label>
                    <select id="type" name="type" required>
                        <option value="">Sélectionner...</option>
                        @if($clients)<option value="clients" @selected(old('type') === 'clients')>Clients et rattachement agence</option>@endif
                        @if($finance)
                            <option value="factures" @selected(old('type') === 'factures')>Factures / reprises Sage</option>
                            <option value="encaissements" @selected(old('type') === 'encaissements')>Encaissements</option>
                            <option value="avoirs" @selected(old('type') === 'avoirs')>Avoirs</option>
                        @endif
                    </select>
                </div>
                <div class="field"><label for="fichier">Fichier CSV</label><input id="fichier" name="fichier" type="file" accept=".csv,text/csv" required><small class="muted">Le fichier est conservé temporairement sur le stockage privé. Aucun enregistrement n'est créé lors de cette étape.</small></div>
                <button type="submit" class="btn btn-primary">Charger le fichier</button>
            </form>
            @else
                <p class="muted" role="status"><strong>Consultation seule :</strong> votre profil peut consulter le centre et son historique, mais ne peut ni charger ni confirmer des imports. Adressez-vous à une personne habilitée pour les opérations d’importation.</p>
            @endif
            <div class="import020-modeles"><h3>Modèles et formats</h3>
                @if($clients)<a href="{{ asset('modeles/fortitude_clients_020.csv') }}" download>Modèle clients CSV</a>@endif
                @if($finance)
                    <a href="{{ asset('modeles/fortitude_factures.csv') }}" download>Modèle factures</a>
                    <a href="{{ asset('modeles/fortitude_encaissements.csv') }}" download>Modèle encaissements</a>
                    <a href="{{ asset('modeles/fortitude_avoirs.csv') }}" download>Modèle avoirs</a>
                @endif
            </div>
        </section>
        <aside class="import020-panel import020-help">
            <h2>Procédure contrôlée</h2>
            <ol><li><strong>Charger</strong> le fichier exporté de votre outil.</li><li><strong>Associer</strong> les colonnes source aux champs Fortitude.</li><li><strong>Contrôler</strong> les erreurs et les doublons.</li><li><strong>Confirmer</strong> explicitement l'import si tout est valide.</li></ol>
            <p>Les montants doivent utiliser le format <code>1250.00</code> et les dates <code>AAAA-MM-JJ</code>. Les agences et clients liés doivent déjà exister dans la société active.</p>
            <p>Les paiements rejetés, les avoirs et les reprises de solde restent soumis aux règles V2.</p>
            <p><strong>Excel :</strong> utiliser « Enregistrer sous » → CSV UTF-8. L'import de fichiers <code>.xlsx</code> natifs n'est pas encore activé.</p>
        </aside>
    </div>
    <section class="import020-panel"><h2>Derniers imports confirmés</h2>
        <div class="import020-tablewrap"><table class="table"><thead><tr><th>Date</th><th>Type</th><th>Nombre</th><th>Utilisateur</th></tr></thead><tbody>
            @forelse($historique as $lot)
                <tr><td>{{ $lot->created_at }}</td><td>{{ ucfirst($lot->type) }}</td><td class="import020-number">{{ $lot->nombre }}</td><td>#{{ $lot->user_id }}</td></tr>
            @empty<tr><td colspan="4" class="muted">Aucun lot confirmé pour cette société.</td></tr>@endforelse
        </tbody></table></div>
    </section>
</section>
@endsection
