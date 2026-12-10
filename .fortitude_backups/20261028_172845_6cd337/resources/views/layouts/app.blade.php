<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#263440"><link rel="manifest" href="/manifest.webmanifest">
<title>Fortitude Partners</title><link rel="stylesheet" href="/css/fortitude.css"></head>
<body><div class="shell"><aside class="sidebar"><strong>FORTITUDE <small>PARTNERS</small></strong>
<nav><a href="{{ route('tableau-de-bord') }}">Tableau de bord</a><a href="{{ route('clients.index') }}">Clients</a>
{{-- MENU-FACTURES --}} {{-- MENU-RECOUVREMENT --}}</nav></aside>
<div class="main"><header class="top"><span>Gestion financière</span><div class="actions">
<form method="post" action="{{ route('societe.changer') }}">@csrf
<select name="societe_id" onchange="this.form.submit()" aria-label="Société active">
@foreach(\Illuminate\Support\Facades\DB::table('societes')->where('actif',1)->where(function($q) {
    if(auth()->user()->acces_groupe==='aucun') $q->whereIn('id',\Illuminate\Support\Facades\DB::table('user_societes')->where('user_id',auth()->id())->select('societe_id'));
})->get() as $societe)
<option value="{{ $societe->id }}" @selected(session('societe_active_id')==$societe->id)>{{ $societe->nom }}</option>
@endforeach</select></form><form method="post" action="{{ route('deconnexion') }}">@csrf<button>Déconnexion</button></form></div></header>
<main>@yield('content')</main></div></div><nav class="mobile-nav"><a href="{{ route('tableau-de-bord') }}">Accueil</a><a href="{{ route('clients.index') }}">Clients</a></nav>
<script>if('serviceWorker' in navigator){navigator.serviceWorker.register('/sw.js').catch(()=>{});}</script></body></html>
