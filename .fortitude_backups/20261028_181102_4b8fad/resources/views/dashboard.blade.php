@extends('layouts.app')
@section('content')
<h1>Tableau de bord</h1><p class="muted">Société pilote : Aegis Alarm 24. Les indicateurs financiers seront activés avec le module Facturation.</p>
<section class="metrics"><article><span>Clients</span><strong>{{ \App\Models\Client::count() }}</strong></article>
<article><span>Facturation</span><strong>À venir</strong></article><article><span>Recouvrement</span><strong>À venir</strong></article></section>
@endsection
