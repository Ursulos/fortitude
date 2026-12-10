@extends('layouts.app')
@section('content')
    <p><a href="{{ route('clients.show', $client) }}">Retour à la fiche</a></p>
    <h1>Modifier le client</h1>
    <p class="muted">{{ $client->nom }} · {{ $client->code }}</p>
    <form class="form-panel" method="post" action="{{ route('clients.update', $client) }}">
        @include('clients._form')
    </form>
@endsection
