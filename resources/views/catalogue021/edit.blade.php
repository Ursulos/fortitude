@extends('layouts.app')
@section('content')
@include('catalogue021.styles')
<div class="catalogue021">
    <div class="page-heading"><div><h1>{{ $element->nom }}</h1>
        <p class="muted">Référence {{ $element->code }} · Société active uniquement</p></div>
        <a href="{{ route('catalogue021.index') }}" class="c021-btn c021-mutedbtn">Retour au catalogue</a>
    </div>
    @if($errors->any())
        <div class="c021-card" role="alert"><strong>Veuillez corriger les erreurs.</strong>
            <ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div class="c021-card">
        <p><strong>{{ $element->code }}</strong> — {{ $element->nature === 'service' ? 'Service' : 'Produit' }} · {{ $element->actif ? 'Actif' : 'Inactif' }}</p>
        <p class="c021-help">Prix HT : {{ number_format((float) $element->prix_ht, 2, ',', ' ') }} MGA · TVA {{ number_format((float) $element->tva_taux * 100, 2, ',', ' ') }} %</p>
    </div>
    @if($peutEcrire)
        <details class="c021-accordion" @if($errors->any()) open @endif>
            <summary>Modifier cette référence</summary>
            <div class="c021-accordion-body">
                <form method="post" action="{{ route('catalogue021.update', ['reference' => $element->id]) }}">
                    @csrf @method('PUT')
                    @include('catalogue021.form')
                    <div class="c021-actions"><button type="submit" class="c021-btn">Enregistrer les modifications</button></div>
                </form>
            </div>
        </details>
    @else
        <p class="c021-help">Vous disposez d'un accès en lecture seule.</p>
    @endif
    <details class="c021-accordion">
        <summary>Historique des modifications (15 dernières)</summary>
        <div class="c021-accordion-body">
            @if($historique->isEmpty())<p>Aucune modification enregistrée.</p>
            @else
                <ol class="c021-history">
                    @foreach($historique as $evt)
                        @php($avant = is_string($evt->avant) ? json_decode($evt->avant, true) : (array) ($evt->avant ?? []))
                        @php($apres = is_string($evt->apres) ? json_decode($evt->apres, true) : (array) ($evt->apres ?? []))
                        <li>
                            <strong>{{ $evt->action === 'create' ? 'Création' : 'Modification' }}</strong>
                            <span class="c021-help">· {{ $evt->created_at }} · utilisateur #{{ $evt->user_id }}</span>
                            @if(isset($avant['prix_ht'], $apres['prix_ht']) && $avant['prix_ht'] !== $apres['prix_ht'])
                                <div>Prix HT : {{ $avant['prix_ht'] }} → {{ $apres['prix_ht'] }} MGA</div>
                            @endif
                            @if(isset($avant['tva_taux'], $apres['tva_taux']) && $avant['tva_taux'] !== $apres['tva_taux'])
                                <div>Taux TVA : {{ $avant['tva_taux'] }} → {{ $apres['tva_taux'] }}</div>
                            @endif
                            @if(isset($avant['actif'], $apres['actif']) && $avant['actif'] !== $apres['actif'])
                                <div>Statut : {{ $avant['actif'] ? 'Actif' : 'Inactif' }} → {{ $apres['actif'] ? 'Actif' : 'Inactif' }}</div>
                            @endif
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </details>
</div>
@endsection
