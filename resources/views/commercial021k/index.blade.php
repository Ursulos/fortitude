@extends('layouts.app')
@section('content')
<link rel="stylesheet" href="{{ asset('css/fortitude021k.css') }}?v=1">
<main class="k21">
    <header class="k21-header"><div><p class="k21-eyebrow">PILOTAGE COMMERCIAL · SOCIÉTÉ ACTIVE</p>
        <h1>Objectifs et performance des commerciaux</h1>
        <p>Activités, propositions validées, contrats démarrés et résiliations. Données attribuées uniquement quand une référence fiable existe.</p>
    </div><a class="k21-link" href="{{ route('commercial.index') }}">Ouvrir le CRM</a></header>
    @if(session('succes'))<p class="k21-ok" role="status">{{ session('succes') }}</p>@endif
    @if($errors->any())<div class="k21-errors" role="alert"><strong>Vérifier la saisie</strong><ul>@foreach($errors->all() as $erreur)<li>{{ $erreur }}</li>@endforeach</ul></div>@endif
    <form class="k21-filters" method="get" action="{{ route('performance021k.index') }}">
        <label>Du (mois) <input type="month" name="du" value="{{ $du }}" required></label>
        <label>Au (mois) <input type="month" name="au" value="{{ $au }}" required></label>
        <label>Agence des documents <select name="agence"><option value="">Toutes les agences</option>
            @foreach($agences as $a)<option value="{{ $a->id }}" @selected($agence===$a->id)>{{ $a->nom }}</option>@endforeach
        </select></label>
        <button>Actualiser</button>
    </form>
    <section class="k21-cards" aria-label="Synthèse commerciale">
        <article class="k21-card"><span>Production validée attribuée (HT)</span><strong>{{ number_format((float)$bilan['total_attribue'],0,',',' ') }} Ar</strong><small>Proformas validées et devis natifs acceptés sur la période</small></article>
        <article class="k21-card"><span>Commerciaux suivis</span><strong>{{ count($bilan['rows']) }}</strong><small>Actifs et inactifs conservés</small></article>
        <article class="k21-card"><span>Résiliations attribuées</span><strong>{{ array_sum(array_map(static fn($r) => $r->resiliations, $bilan['rows'])) }}</strong><small>Résiliations confirmées par date d'effet</small></article>
        <article class="k21-card"><span>Revenu récurrent exposé / mois</span><strong>{{ number_format((float)$bilan['recurrent_perdu'],0,',',' ') }} Ar</strong><small>Équivalent mensuel HT estimé, pas une perte encaissée</small></article>
    </section>
    <section class="k21-panel"><h2>Évolution des proformas validées (HT)</h2>
        <p class="k21-muted">Tous les documents de la société, y compris ceux sans commercial attribué ; période {{ $du }} → {{ $au }}.</p>
        @php
            $maxMois = max(array_merge([1.0], array_map(static fn($x) => (float) $x['montant'], $bilan['months'])));
        @endphp
        <div class="k21-chart" role="img" aria-label="Répartition mensuelle des proformas validées, incluant les éléments non attribués">
        @forelse($bilan['months'] as $m)
            <div class="k21-column" title="{{ $m['label'] }} : {{ number_format((float)$m['montant'],0,',',' ') }} Ar">
                <span>{{ number_format((float)$m['montant'],0,',',' ') }}</span>
                <div class="k21-bar-space"><div class="k21-bar" style="height: {{ max(2,round((float)$m['montant']/$maxMois*100)) }}%"></div></div>
                <small>{{ $m['label'] }}</small>
            </div>
        @empty<p>Aucune proforma validée sur cette période.</p>@endforelse
        </div>
    </section>
    <section class="k21-panel"><h2>Tableau de performance par commercial</h2><p class="k21-muted">Les objectifs sont la somme des mois sélectionnés. « — » signifie qu'aucun objectif chiffré n'a été saisi.</p>
        <div class="k21-scroll"><table><thead><tr><th>Commercial</th><th>Proformas + devis natifs acceptés</th><th>Production HT</th><th>dont devis natifs</th><th>Récurrent mensuel natif</th><th>Objectif HT</th><th>Réalisation</th><th>Prospects attribués</th><th>Visites</th><th>Contrats démarrés</th><th>Résiliations</th></tr></thead><tbody>
        @forelse($bilan['rows'] as $r)
        <tr><th scope="row">{{ $r->nom }} @unless($r->actif)<small>(inactif)</small>@endunless</th>
            <td>{{ $r->proformas + $r->natifs_acceptes }}</td><td>{{ number_format((float)$r->proformas_ht + (float)$r->natifs_ht,0,',',' ') }}</td><td>{{ number_format((float)$r->natifs_ht,0,',',' ') }}</td><td>{{ number_format((float)$r->natifs_recurrent,0,',',' ') }}</td>
            <td>{{ $r->objectif_ht==='0.00' ? '—' : number_format((float)$r->objectif_ht,0,',',' ') }}</td>
            <td>{{ $r->taux_objectif===null ? '—' : number_format($r->taux_objectif,1,',',' ').' %' }}</td>
            <td>{{ $r->prospects }}</td><td>{{ $r->visites }} <small>/ {{ $r->objectif_visites ?: '—' }}</small></td>
            <td>{{ $r->contrats }} <small>/ {{ $r->objectif_contrats ?: '—' }}</small></td><td>{{ $r->resiliations }}</td>
        </tr>
        @empty<tr><td colspan="11">Aucun commercial enregistré pour cette société.</td></tr>@endforelse
        </tbody></table></div>
    </section>
    <details class="k21-panel"><summary>Statistiques complémentaires <small>Devis, taux, impact contractuel</small></summary>
        <div class="k21-inner k21-scroll"><table><thead><tr><th>Commercial</th><th>Devis datés</th><th>Devis actuellement validés</th><th>Taux devis validés</th><th>Prospects convertis</th><th>Conversion de cohorte</th><th>Équiv. mensuel résilié HT</th></tr></thead><tbody>
        @foreach($bilan['rows'] as $r)<tr><th scope="row">{{ $r->nom }}</th><td>{{ $r->devis }}</td><td>{{ $r->devis_valides }}</td><td>{{ $r->taux_devis===null ? '—' : number_format($r->taux_devis,1,',',' ').' %' }}</td><td>{{ $r->prospects_convertis }}</td><td>{{ $r->taux_conversion===null ? '—' : number_format($r->taux_conversion,1,',',' ').' %' }}</td><td>{{ number_format((float)$r->recurrent_perdu,0,',',' ') }}</td></tr>@endforeach
        </tbody></table></div>
    </details>
    <details class="k21-panel"><summary>Documents à attribuer <small>Contrôle de qualité des données</small></summary>
        <div class="k21-inner"><p>Ces volumes sont exclus des classements individuels ; les proformas concernées restent incluses dans le graphique global.</p>
            <div class="k21-cards k21-missing">@foreach($bilan['non_attribues'] as $type=>$nombre)<div class="k21-mini"><strong>{{ $nombre }}</strong><span>{{ ucfirst($type) }} non attribués</span></div>@endforeach</div>
        </div>
    </details>
    @if($peutAdministrer)
    <details class="k21-panel" @if($errors->any()) open @endif><summary>Administration des performances <small>Réservée à la direction</small></summary>
        <div class="k21-inner k21-admin">
            <form method="post" action="{{ route('performance021k.commercial') }}">@csrf<h3>Ajouter un commercial</h3><label>Nom <input name="nom" maxlength="100" required value="{{ old('nom') }}"></label><button>Ajouter</button></form>
            <form method="post" action="{{ route('performance021k.objectif') }}">@csrf<h3>Fixer un objectif mensuel</h3>
                <label>Commercial <select name="commercial_id" required><option value="">Sélectionner</option>@foreach($commerciaux as $c)@if($c->actif)<option value="{{ $c->id }}">{{ $c->nom }}</option>@endif @endforeach</select></label>
                <label>Mois <input type="month" name="periode" value="{{ old('periode',now()->format('Y-m')) }}" required></label>
                <label>Objectif proformas validées HT (Ar) <input type="number" min="0" step="0.01" name="objectif_proformas_ht" required value="{{ old('objectif_proformas_ht','0') }}"></label>
                <label>Objectif contrats démarrés <input type="number" min="0" name="objectif_contrats" required value="{{ old('objectif_contrats','0') }}"></label>
                <label>Objectif visites documentées <input type="number" min="0" name="objectif_visites" required value="{{ old('objectif_visites','0') }}"></label><button>Enregistrer l'objectif</button>
            </form>
            <form method="post" action="{{ route('performance021k.attribution') }}">@csrf<h3>Attribuer un document existant</h3>
                <p class="k21-muted">Utiliser l'identifiant de la fiche dans Fortitude. Les devis ou proformas déjà attribués en V2 ne peuvent pas être transférés depuis ce formulaire.</p>
                <label>Document <select name="source_type" required>@foreach(['prospect'=>'Prospect','opportunite'=>'Opportunité','devis'=>'Devis','proforma'=>'Proforma','contrat'=>'Contrat'] as $key=>$name)<option value="{{ $key }}">{{ $name }}</option>@endforeach</select></label>
                <label>ID du document <input type="number" min="1" name="source_id" required></label>
                <label>Commercial <select name="commercial_id" required><option value="">Sélectionner</option>@foreach($commerciaux as $c)@if($c->actif)<option value="{{ $c->id }}">{{ $c->nom }}</option>@endif @endforeach</select></label>
                <button>Enregistrer l'attribution</button>
            </form>
        </div>
    </details>
    <details class="k21-panel"><summary>Historique des modifications <small>20 dernières actions, toutes périodes</small></summary>
        <div class="k21-inner k21-scroll"><table><thead><tr><th>Date</th><th>Action</th><th>Objet</th><th>ID</th><th>Utilisateur</th></tr></thead><tbody>
        @forelse($journal as $h)<tr><td>{{ $h->created_at }}</td><td>{{ $h->action }}</td><td>{{ $h->objet_type }}</td><td>{{ $h->objet_id }}</td><td>{{ $h->created_by ?? 'Système' }}</td></tr>
        @empty<tr><td colspan="5">Aucune modification enregistrée.</td></tr>@endforelse
        </tbody></table></div>
    </details>
    @endif
    <details class="k21-panel"><summary>Définitions des indicateurs <small>Contrôle d'interprétation</small></summary><div class="k21-inner">
        <p><strong>Production HT :</strong> somme des quatre montants HT des proformas datées de validation dans la période, attribuées à un commercial. Ne pas additionner à nouveau les contrats correspondants.</p>
        <p><strong>Contrats démarrés :</strong> contrats dont la date de début est dans la période. Cela ne certifie ni une signature sur cette période ni une facture encaissée.</p>
        <p><strong>Devis natifs :</strong> les devis commerciaux de Fortitude sont comptés dans les devis datés (émis, acceptés, refusés) et leur montant accepté entre dans la production à la date d’acceptation, comme une proforma validée. Un devis sans commercial attribué figure parmi les documents non attribués.</p>
        <p><strong>Devis validés :</strong> état actuel des devis datés de la période, non la date historique d'acceptation.</p>
        <p><strong>Conversion de cohorte :</strong> prospects créés sur la période et attribués, reliés par une opportunité à un contrat non brouillon à la date de consultation. Les contrats non reliés ne sont pas inventés.</p>
        <p><strong>Visites :</strong> activités CRM de type visite, attribuées au responsable de l'opportunité ou du prospect.</p>
        <p><strong>Résiliations :</strong> demandes confirmées dont la date d'effet est dans la période ; le revenu mensuel perdu est une estimation contractuelle.</p>
        <p><strong>CA facturé / encaissé par commercial :</strong> non affiché sans une affectation de facture traçable. Le chiffre d'affaires HT des proformas ne doit pas être présenté comme un encaissement.</p>
        <p><strong>Agence :</strong> agence de la proforma, du devis ou du client selon la source. Les documents sans agence fiable sont exclus d'un filtre d'agence.</p>
    </div></details>
</main>
@endsection
