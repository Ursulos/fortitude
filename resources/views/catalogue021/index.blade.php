@extends('layouts.app')
@section('content')
@include('catalogue021.styles')
<div class="catalogue021">
    <div class="page-heading"><div>
        <h1>Catalogue produits et services</h1>
        <p class="muted">Références propres à la société active · Prix unitaires HT en ariary · Gestion indépendante de la facturation.</p>
    </div></div>
    <div class="c021-metrics" aria-label="Synthèse du catalogue">
        <div class="c021-metric"><small>Références</small><strong>{{ (int) ($compteurs->total ?? 0) }}</strong></div>
        <div class="c021-metric"><small>Actives</small><strong>{{ (int) ($compteurs->actifs ?? 0) }}</strong></div>
        <div class="c021-metric"><small>Récurrentes</small><strong>{{ (int) ($compteurs->recurrentes ?? 0) }}</strong></div>
    </div>
    @if($errors->any())
        <div class="c021-card" role="alert"><strong>Vérifie les données saisies.</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if($peutEcrire)
        <details class="c021-accordion" @if($errors->any()) open @endif>
            <summary>Ajouter une référence au catalogue</summary>
            <div class="c021-accordion-body">
                <form method="post" action="{{ route('catalogue021.store') }}">
                    @csrf
                    @include('catalogue021.form')
                    <div class="c021-actions"><button type="submit" class="c021-btn">Enregistrer la référence</button></div>
                </form>
            </div>
        </details>
    @else
        <p class="c021-help">Consultation seule : votre profil ne permet pas de modifier les tarifs.</p>
    @endif
    <details class="c021-accordion" @if(request()->filled('q') || request()->filled('nature') || request()->has('actif')) open @endif>
        <summary>Recherche et filtres</summary>
        <div class="c021-accordion-body">
            <form method="get" action="{{ route('catalogue021.index') }}" class="c021-formgrid">
                <div class="c021-field"><label for="filtre-q">Référence ou désignation</label>
                    <input id="filtre-q" name="q" maxlength="100" value="{{ $filtres['q'] ?? '' }}"></div>
                <div class="c021-field"><label for="filtre-nature">Nature</label><select id="filtre-nature" name="nature">
                    <option value="">Toutes</option>
                    <option value="service" @selected(($filtres['nature'] ?? '') === 'service')>Services</option>
                    <option value="produit" @selected(($filtres['nature'] ?? '') === 'produit')>Produits</option>
                </select></div>
                <div class="c021-field"><label for="filtre-actif">Statut</label><select id="filtre-actif" name="actif">
                    <option value="">Tous</option>
                    <option value="1" @selected(($filtres['actif'] ?? '') === '1')>Actif</option>
                    <option value="0" @selected(($filtres['actif'] ?? '') === '0')>Inactif</option>
                </select></div>
                <div class="c021-actions c021-wide"><button class="c021-btn" type="submit">Filtrer</button>
                    <a class="c021-btn c021-mutedbtn" href="{{ route('catalogue021.index') }}">Réinitialiser</a></div>
            </form>
        </div>
    </details>
    <section class="c021-card" aria-label="Liste des références">
        <h2>Références de la société</h2>
        <p class="c021-help">Affichage limité à 15 lignes par page. Les références inactives restent consultables.</p>
        <div class="c021-tablewrap"><table class="c021-table">
            <thead><tr><th>Référence</th><th>Désignation</th><th>Nature</th><th>Périodicité</th><th>Prix HT (MGA)</th><th>TVA</th><th>Statut</th><th>Action</th></tr></thead>
            <tbody>
                @forelse($references as $reference)
                    <tr>
                        <td><a class="c021-link" href="{{ route('catalogue021.edit', ['reference' => $reference->id]) }}">{{ $reference->code }}</a></td>
                        <td><strong>{{ $reference->nom }}</strong>@if($reference->categorie)<small class="c021-help" style="display:block">{{ $reference->categorie }}</small>@endif</td>
                        <td>{{ $reference->nature === 'service' ? 'Service' : 'Produit' }}</td>
                        <td>{{ ucfirst($reference->frequence) }}</td>
                        <td>{{ number_format((float) $reference->prix_ht, 2, ',', ' ') }}</td>
                        <td>{{ number_format(((float) $reference->tva_taux) * 100, 2, ',', ' ') }} %</td>
                        <td><span class="c021-pill @unless($reference->actif) inactive @endunless">{{ $reference->actif ? 'Actif' : 'Inactif' }}</span></td>
                        <td>
                            @if($peutEcrire)
                                <form method="post" action="{{ route('catalogue021.statut', ['reference' => $reference->id]) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="actif" value="{{ $reference->actif ? '0' : '1' }}">
                                    <button type="submit" class="c021-btn c021-mutedbtn">{{ $reference->actif ? 'Désactiver' : 'Réactiver' }}</button>
                                </form>
                            @else
                                <a class="c021-link" href="{{ route('catalogue021.edit', ['reference' => $reference->id]) }}">Consulter</a>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="8">Aucune référence pour ces critères. Le catalogue de cette société peut être encore vide.</td></tr>
                @endforelse
            </tbody>
        </table></div>
        <div class="c021-pagination">{{ $references->links() }}</div>
    </section>
</div>
@endsection
