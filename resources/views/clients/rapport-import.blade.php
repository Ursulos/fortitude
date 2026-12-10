@extends('layouts.app')
@section('content')
    <h1>Rapport d'import des clients</h1>
    <p><strong>{{ $resultat->importes }}</strong> clients importés ; <strong>{{ $resultat->rejetes }}</strong> enregistrements rejetés.</p>
    <p><a class="button-link" href="{{ route('clients.index') }}">Voir les clients</a>
       <a class="button-link" href="{{ route('clients.import') }}">Importer un autre fichier</a></p>
    @if($resultat->rejetes > 0)
        <h2>Enregistrements rejetés</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Enregistrement CSV</th><th>Code client</th><th>Motif</th></tr></thead>
            <tbody>
                @foreach($resultat->rejets as $rejet)
                    <tr><td>{{ $rejet['ligne'] }}</td><td>{{ $rejet['code'] }}</td><td>{{ $rejet['motif'] }}</td></tr>
                @endforeach
            </tbody>
        </table></div>
    @endif
    <p class="muted">Ce rapport n'est pas conservé après la fermeture de cette page. Copiez les rejets si vous souhaitez les traiter.</p>
@endsection
