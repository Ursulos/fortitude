@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021i.css') }}?v=1">
@php
    $nombre = static fn($n) => number_format((float)$n, 2, ',', ' ');
    $nbArticles = $inventaire->count();
    $nbMateriels = $installations->sum('installe');
    $totalDepot = $inventaire->sum('disponible');
@endphp
<main class="st21">
    <header class="st21-header">
        <div><p class="st21-eyebrow">GESTION DES ÉQUIPEMENTS</p><h1>Stock et matériel chez les clients</h1>
            <p>Un seul journal pour suivre les achats, les installations et les retours liés aux résiliations.</p></div>
        <a href="{{ route('catalogue021.index') }}">Catalogue commercial</a>
    </header>
    @if(session('succes'))<p class="st21-ok" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="st21-error" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>@endif
    <div class="st21-kpis">
        <article><span>Articles suivis</span><strong>{{ $nbArticles }}</strong></article>
        <article><span>Unités au dépôt</span><strong>{{ $nombre($totalDepot) }}</strong></article>
        <article><span>Unités chez les clients</span><strong>{{ $nombre($nbMateriels) }}</strong></article>
        <article><span>Articles sous seuil</span><strong>{{ $alertes }}</strong></article>
    </div>
    <p class="st21-note">Les indicateurs affichent le stock actuel. Le filtre « Au » s'applique seulement au tableau d'inventaire historique ; le parc client reste calculé à aujourd'hui. Le suivi est réalisé par société, et par site client lorsqu'il est renseigné.</p>
    <form class="st21-filter" method="get" action="{{ route('stock021i.index') }}">
        <label>Matériel chez un client
            <select name="client"><option value="">Tous les clients</option>
                @foreach($clients as $c)<option value="{{ $c->id }}" @selected($client===$c->id)>{{ $c->code }} — {{ $c->nom }}</option>@endforeach
            </select>
        </label>
        <label>Inventaire au <input type="date" name="au" max="{{ now()->toDateString() }}" value="{{ $filtres['au'] ?? '' }}"></label>
        <button type="submit">Appliquer</button>
        <a href="{{ route('stock021i.index') }}">Effacer</a>
    </form>

    @if($peutEcrire)
    <details class="st21-section" @if($errors->any()) open @endif>
        <summary>Enregistrer un mouvement <small>Installation, retour de résiliation, achat, SAV ou inventaire</small></summary>
        <div class="st21-body">
            <p><strong>Installation :</strong> sélectionner l'article, le client et éventuellement le site. La quantité sort du dépôt et est affectée au client. <strong>Retour :</strong> sélectionner le même client, le même site et la série le cas échéant. La quantité revient au dépôt et quitte le parc client.</p>
            <form method="post" action="{{ route('stock021i.mouvement') }}" class="st21-form">@csrf
                <input type="hidden" name="operation_uuid_021i" value="{{ old('operation_uuid_021i', (string)\Illuminate\Support\Str::uuid()) }}">
                <label>Article<select name="article_id" required><option value="">Choisir un article</option>
                    @foreach($inventaire as $a)@if($a->actif)<option value="{{ $a->id }}" @selected(old('article_id')==$a->id)>{{ $a->reference }} — {{ $a->designation }}{{ $a->suivi_serie_021i ? ' (série obligatoire)' : '' }}</option>@endif @endforeach
                </select></label>
                <label>Type de mouvement<select name="type" required><option value="">Choisir</option>
                    @foreach(\App\Services\StockMateriel021I::LIBELLES as $code=>$libelle)<option value="{{ $code }}" @selected(old('type')===$code)>{{ $libelle }}</option>@endforeach
                </select></label>
                <label>Date<input type="date" name="date_mouvement" required max="{{ now()->toDateString() }}" value="{{ old('date_mouvement',now()->toDateString()) }}"></label>
                <label>Quantité<input type="number" name="quantite" min="0.01" step="0.01" required value="{{ old('quantite','1') }}"></label>
                <label>Client (obligatoire pour installation / retour)
                    <select name="client_id"><option value="">Sans client (mouvement de dépôt)</option>
                        @foreach($clients as $c)<option value="{{ $c->id }}" @selected(old('client_id')==$c->id)>{{ $c->code }} — {{ $c->nom }}</option>@endforeach
                    </select></label>
                <label>Site du client (facultatif, doit appartenir au client)
                    <select name="site_client_id_021i"><option value="">Sans site précis</option>
                        @foreach($sites as $s)<option value="{{ $s->id }}" @selected(old('site_client_id_021i')==$s->id)>{{ $s->code }} — {{ $s->nom }} (client n° {{ $s->client_id }})</option>@endforeach
                    </select></label>
                <label>Numéro de série<input name="numero_serie" maxlength="80" value="{{ old('numero_serie') }}" placeholder="Obligatoire pour un article sérialisé"></label>
                <label>Dossier de résiliation (pour un retour)
                    <select name="resiliation_id_021i"><option value="">Non renseigné</option>
                        @foreach($resiliations as $r)<option value="{{ $r->id }}" @selected(old('resiliation_id_021i')==$r->id)>N° {{ $r->id }} — {{ $r->nature }} du {{ $r->date_resiliation }} (client n° {{ $r->client_id }})</option>@endforeach
                    </select></label>
                <label>Document justificatif<input name="reference_document" maxlength="80" required value="{{ old('reference_document') }}" placeholder="Bon d'installation, retour, achat, inventaire..."></label>
                <label>Observations<input name="observations" maxlength="2000" value="{{ old('observations') }}"></label>
                <div class="st21-full"><button type="submit">Enregistrer le mouvement</button><small>Le journal est conservé sans suppression. Corriger les erreurs par un mouvement documenté.</small></div>
            </form>
        </div>
    </details>
    <details class="st21-section" @if($errors->has('reference') || $errors->has('designation')) open @endif>
        <summary>Créer un article <small>Références physiques, seuils et numéro de série</small></summary>
        <div class="st21-body">
            <form method="post" action="{{ route('stock021i.article') }}" class="st21-form">@csrf
                <label>Référence<input name="reference" maxlength="40" value="{{ old('reference') }}" required></label>
                <label>Désignation<input name="designation" maxlength="200" value="{{ old('designation') }}" required></label>
                <label>Catégorie<input name="categorie" maxlength="100" value="{{ old('categorie') }}"></label>
                <label>Unité<input name="unite" maxlength="20" value="{{ old('unite','pièce') }}"></label>
                <label>Seuil d'alerte<input type="number" name="seuil_alerte" min="0" value="{{ old('seuil_alerte','0') }}"></label>
                <label>Prix d'achat indicatif HT (Ar)<input type="number" name="prix_achat" min="0" step="0.01" value="{{ old('prix_achat') }}"></label>
                <label>Suivi individuel<select name="suivi_serie_021i"><option value="0">Quantités par article</option><option value="1" @selected(old('suivi_serie_021i')==='1')>Numéro de série obligatoire</option></select></label>
                <div class="st21-full"><button type="submit">Créer l'article</button></div>
            </form>
        </div>
    </details>
    @endif

    <details class="st21-section" open>
        <summary>Matériel installé chez les clients <small>{{ $installations->count() }} ligne(s) · parc net des retours</small></summary>
        <div class="st21-body st21-table">
            <table><thead><tr><th>Client</th><th>Site</th><th>Article</th><th>Quantité installée</th></tr></thead><tbody>
                @forelse($installations as $r)<tr>
                    <td><a href="{{ route('stock021i.client',$r->client_id) }}">{{ $r->client_code }} — {{ $r->client_nom }}</a></td>
                    <td>{{ $r->site_nom ?? 'Site non précisé' }}</td><td>{{ $r->reference }} · {{ $r->designation }}</td><td>{{ $nombre($r->installe) }}</td>
                </tr>@empty<tr><td colspan="4">Aucun matériel actuellement affecté aux clients sélectionnés.</td></tr>@endforelse
            </tbody></table>
        </div>
    </details>
    <details class="st21-section">
        <summary>Inventaire du dépôt <small>{{ $nbArticles }} référence(s) · seuils et quantités</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Référence</th><th>Article</th><th>Entrées</th><th>Sorties</th><th>Disponible</th><th>Alerte</th>@if($peutEcrire)<th>Gestion</th>@endif</tr></thead><tbody>
            @forelse($inventaire as $a)
            <tr><td>{{ $a->reference }}</td><td>{{ $a->designation }} @if(!$a->actif)<small>(inactif)</small>@endif</td>
                <td>{{ $nombre($a->entrees) }}</td><td>{{ $nombre($a->sorties) }}</td><td>{{ $nombre($a->disponible) }}</td>
                <td>@if((float)$a->disponible<0)À régulariser @elseif((float)$a->disponible===0)Rupture @elseif($a->seuil_alerte!==null && (float)$a->disponible<=(float)$a->seuil_alerte)Sous le seuil @else OK @endif</td>
                @if($peutEcrire)<td><details class="st21-inline"><summary>Modifier</summary>
                <form method="post" action="{{ route('stock021i.article.update',$a->id) }}" class="st21-mini">@csrf @method('PUT')
                    <label>Désignation<input name="designation" value="{{ $a->designation }}" maxlength="200" required></label>
                    <label>Catégorie<input name="categorie" value="{{ $a->categorie }}" maxlength="100"></label>
                    <label>Unité<input name="unite" value="{{ $a->unite }}" maxlength="20"></label>
                    <label>Seuil<input type="number" name="seuil_alerte" value="{{ $a->seuil_alerte }}" min="0"></label>
                    <label>Prix achat HT<input type="number" name="prix_achat" value="{{ $a->prix_achat }}" step="0.01" min="0"></label>
                    <label>Séries<select name="suivi_serie_021i"><option value="0" @selected(!$a->suivi_serie_021i)>Sans suivi obligatoire</option><option value="1" @selected($a->suivi_serie_021i)>Série obligatoire</option></select></label>
                    <label>Statut<select name="actif"><option value="1" @selected($a->actif)>Actif</option><option value="0" @selected(!$a->actif)>Inactif</option></select></label>
                    <button type="submit">Enregistrer</button>
                </form></details></td>@endif</tr>
            @empty<tr><td colspan="{{ $peutEcrire ? 7 : 6 }}">Aucun article créé pour cette société.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    <details class="st21-section">
        <summary>Numéros de série chez les clients <small>{{ $series->count() }} série(s) affectée(s)</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Client</th><th>Site</th><th>Matériel</th><th>Série</th></tr></thead><tbody>
            @forelse($series as $s)<tr><td><a href="{{ route('stock021i.client',$s->client_id) }}">Client n° {{ $s->client_id }}</a></td><td>{{ $s->site_client_id_021i ?? '—' }}</td><td>{{ $s->designation }}</td><td>{{ $s->numero_serie }}</td></tr>
            @empty<tr><td colspan="4">Aucune série installée ou référencée.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    <details class="st21-section">
        <summary>Historique des mouvements <small>Achats, installations, retours, corrections · non effaçable</small></summary>
        <div class="st21-body st21-table"><table><thead><tr><th>Date</th><th>Type</th><th>Article</th><th>Quantité</th><th>Client</th><th>Série</th><th>Document</th></tr></thead><tbody>
            @forelse($mouvements as $m)<tr><td>{{ $m->date_mouvement }}</td><td>{{ \App\Services\StockMateriel021I::LIBELLES[$m->type] ?? $m->type }}</td><td>{{ $m->article_reference }} · {{ $m->article_designation }}</td><td>{{ $nombre($m->quantite) }}</td><td>{{ $m->client_nom ?? '—' }}</td><td>{{ $m->numero_serie ?? '—' }}</td><td>{{ $m->reference_document ?? '—' }}</td></tr>
            @empty<tr><td colspan="7">Aucun mouvement.</td></tr>@endforelse
        </tbody></table>{{ $mouvements->links() }}</div>
    </details>
</main>
@endsection
