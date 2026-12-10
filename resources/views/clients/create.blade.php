@extends('layouts.app')
@section('content')
    <p><a href="{{ route('clients.index') }}">Retour aux clients</a></p>
    <h1>Nouveau client</h1>
    <p class="muted">Les champs marqués d'un astérisque sont obligatoires.</p>
    <form class="form-panel" method="post" action="{{ route('clients.store') }}">
        @include('clients._form')
    </form>
@endsection
