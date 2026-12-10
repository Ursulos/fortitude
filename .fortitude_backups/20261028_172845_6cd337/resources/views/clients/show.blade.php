@extends('layouts.app')
@section('content')
<p><a href="{{ route('clients.index') }}">Retour aux clients</a></p><h1>{{ $client->nom }}</h1>
<dl><dt>Code</dt><dd>{{ $client->code }}</dd><dt>Téléphone</dt><dd>{{ $client->telephone ?: 'Non renseigné' }}</dd>
<dt>E-mail</dt><dd>{{ $client->email ?: 'Non renseigné' }}</dd><dt>Observations</dt><dd>{{ $client->observations ?: 'Aucune' }}</dd></dl>
@endsection
