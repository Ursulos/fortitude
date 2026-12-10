@extends('layouts.app')
@section('content')
<section class="import020">
    <div class="page-heading"><div><p class="import020-eyebrow">Imports · Étape 3/4</p><h1>Prévisualisation du lot</h1><p class="muted">{{ ucfirst($attente['type']) }}. Les données n'ont pas encore été enregistrées.</p></div></div>
    @if($errors->any())<div class="field-error" role="alert"><ul>@foreach($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
    <div class="import020-stats">
        <div class="import020-stat"><span>Lignes reçues</span><strong>{{ $rapport['total'] }}</strong></div>
        <div class="import020-stat"><span>Lignes valides</span><strong>{{ max(0, $rapport['total'] - count($rapport['erreurs'])) }}</strong></div>
        <div class="import020-stat @if($rapport['erreurs'] !== []) import020-warn @endif"><span>À corriger</span><strong>{{ count($rapport['erreurs']) }}</strong></div>
    </div>
    @if($rapport['erreurs'] !== [])
        <section class="import020-panel"><h2>Erreurs à corriger</h2><p>Le lot ne peut pas être confirmé. Corrigez le CSV puis recommencez l'import.</p>
            <div class="import020-tablewrap"><table><thead><tr><th>Ligne</th><th>Problème</th></tr></thead><tbody>
            @foreach(array_slice($rapport['erreurs'], 0, 100) as $erreur)<tr><td>{{ $erreur['ligne'] }}</td><td>{{ $erreur['motif'] }}</td></tr>@endforeach
            </tbody></table></div>
            @if(count($rapport['erreurs']) > 100)<p class="muted">Seules les 100 premières erreurs sont affichées.</p>@endif
        </section>
    @else
        <section class="import020-panel"><h2>Lot prêt à être confirmé</h2>
            <p>Les validations seront relancées sous transaction au moment de l'import. Aucun montant ne sera recalculé par le centre d'importation : les règles des modules existants restent applicables.</p>
            @if($attente['type'] === 'clients' && $rapport['lignes'] !== [])
                <h3>Aperçu des premières lignes</h3><div class="import020-tablewrap"><table><thead><tr><th>Code</th><th>Client</th><th>Agence</th></tr></thead><tbody>
                    @foreach($rapport['lignes'] as $ligne)<tr><td>{{ $ligne['code'] }}</td><td>{{ $ligne['nom'] }}</td><td>{{ $ligne['agence_code'] }}</td></tr>@endforeach
                </tbody></table></div>
            @endif
            <form method="post" action="{{ route('imports020.confirmer') }}">@csrf
                <input type="hidden" name="jeton" value="{{ $attente['jeton'] }}">
                <label class="import020-confirm"><input type="checkbox" name="confirmation" value="1" required>Je confirme l'import de {{ $rapport['total'] }} ligne(s) dans la société active.</label>
                <button type="submit" class="btn btn-primary">Confirmer et importer</button>
            </form>
        </section>
    @endif
    <div class="import020-actions"><a href="{{ route('imports020.correspondance') }}">Modifier la correspondance</a><a href="{{ route('imports020.index') }}">Retour au centre</a></div>
</section>
@endsection
