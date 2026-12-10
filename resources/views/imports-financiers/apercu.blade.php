@extends('layouts.app')
@section('content')
<div class="page-heading"><div><h1>Prévisualisation — {{ ucfirst($type) }}</h1><p class="muted">Aucune écriture n'a encore été enregistrée.</p></div>
<a class="button-link" href="{{ route('imports-financiers.index') }}">Choisir un autre fichier</a></div>
<div class="metrics">
<article><span>Lignes analysées</span><strong>{{ $rapport['total'] }}</strong></article>
<article><span>Lignes valides</span><strong>{{ count($rapport['lignes']) }}</strong></article>
<article><span>Erreurs bloquantes</span><strong>{{ count($rapport['erreurs']) }}</strong></article>
</div>
@if($rapport['erreurs'] !== [])
    <section class="detail-panel"><h2>Corrections nécessaires</h2>
        <p>Toutes les erreurs doivent être corrigées dans le CSV. Aucune ligne de ce fichier ne sera importée en l'état.</p>
        <div class="table-scroll"><table><thead><tr><th>Ligne CSV</th><th>Motif</th></tr></thead><tbody>
        @foreach($rapport['erreurs'] as $erreur)<tr><td>{{ $erreur['ligne'] }}</td><td>{{ $erreur['motif'] }}</td></tr>@endforeach
        </tbody></table></div>
    </section>
@else
    <section class="detail-panel">
        <h2>Confirmation</h2>
        <p>{{ $rapport['total'] }} ligne(s) seront créées pour la société active. Les doublons, les références et l'autorisation seront revérifiés au moment de l'écriture.</p>
        @if($errors->any())<div class="field-error" role="alert">@foreach($errors->all() as $message)<p>{{ $message }}</p>@endforeach</div>@endif
        <form method="post" action="{{ route('imports-financiers.confirmer') }}" class="form-panel">
            @csrf
            <input type="hidden" name="jeton" value="{{ $jeton }}">
            <label><input type="checkbox" name="confirmation" value="1" required> Je confirme la création des écritures affichées, sans suppression de données.</label>
            <button class="primary" type="submit">Importer {{ count($rapport['lignes']) }} ligne(s)</button>
        </form>
        <p class="muted">La prévisualisation expire au bout de 15 minutes. La confirmation est autorisée une seule fois.</p>
    </section>
@endif
@endsection
