<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Vérification supplémentaire — Fortitude</title><link rel="stylesheet" href="/css/fortitude.css"></head>
<body class="login"><main class="login-card" style="max-width:490px">
<h1>Vérification de sécurité</h1>
<p>Entrez le code à 6 chiffres de votre application d'authentification.</p>
<form method="post" action="{{ route('mfa.valider') }}">@csrf
<label for="code">Code TOTP</label><input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
@error('code')<p class="error">{{ $message }}</p>@enderror
<button class="primary" type="submit">Vérifier</button></form>
<details><summary>Utiliser un code de secours</summary><form method="post" action="{{ route('mfa.secours') }}">@csrf
<label for="code_secours">Code de secours</label><input id="code_secours" name="code_secours" maxlength="60" required>
@error('code_secours')<p class="error">{{ $message }}</p>@enderror
<button type="submit">Utiliser ce code</button></form></details>
<form method="post" action="{{ route('deconnexion') }}">@csrf<button type="submit">Se déconnecter</button></form>
</main></body></html>
