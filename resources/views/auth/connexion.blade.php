<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Connexion — Fortitude</title><link rel="stylesheet" href="/css/fortitude.css">
<link rel="stylesheet" href="/css/fortitude019c.css">
<link rel="icon" type="image/svg+xml" href="/brands/019c/holding.svg"></head>
<body class="login login-019c"><form class="login-card" method="post" action="{{ route('connexion') }}">@csrf
<div class="login-brand-019c">
    <span class="login-mark-019c"><img src="/brands/019c/holding.svg" alt="Emblème Fortitude Partners" width="84" height="84"></span>
    <div><h1>FORTITUDE PARTNERS</h1><p>Accès sécurisé à votre espace de gestion</p></div>
</div>
<label for="email">Adresse e-mail</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username">
<label for="password">Mot de passe</label><input id="password" type="password" name="password" required autocomplete="current-password">
@error('email')<p class="error">{{ $message }}</p>@enderror
<button class="primary" type="submit">Se connecter</button></form></body></html>
