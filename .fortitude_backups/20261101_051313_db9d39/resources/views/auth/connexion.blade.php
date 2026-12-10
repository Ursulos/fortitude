<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Connexion — Fortitude</title><link rel="stylesheet" href="/css/fortitude.css"></head>
<body class="login"><form class="login-card" method="post" action="{{ route('connexion') }}">@csrf
<h1>FORTITUDE PARTNERS</h1><p>Accès sécurisé</p>
<label for="email">Adresse e-mail</label><input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="username">
<label for="password">Mot de passe</label><input id="password" type="password" name="password" required autocomplete="current-password">
@error('email')<p class="error">{{ $message }}</p>@enderror
<button class="primary" type="submit">Se connecter</button></form></body></html>
