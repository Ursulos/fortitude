<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Configurer la double authentification — Fortitude</title><link rel="stylesheet" href="/css/fortitude.css"></head>
<body class="login"><main class="login-card" style="max-width:540px">
<h1>Activer la double authentification</h1>
<p>Compte : {{ $email }}</p>
<p>Dans une application d'authentification (Aegis Authenticator, Google Authenticator, Microsoft Authenticator), ajoutez un compte avec une clé manuelle de type TOTP / 6 chiffres / 30 secondes.</p>
<p><strong>Clé de configuration confidentielle :</strong></p>
<code style="overflow-wrap:anywhere;word-break:break-word;user-select:all">{{ $secret }}</code>
<p>Ne partagez cette clé avec personne. Elle reste chiffrée dans la base de données.</p>
<form method="post" action="{{ route('mfa.activer') }}">@csrf
<label for="code">Code à 6 chiffres affiché par votre application</label>
<input id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
@error('code')<p class="error">{{ $message }}</p>@enderror
<button class="primary" type="submit">Activer et afficher les codes de secours</button>
</form>
<form method="post" action="{{ route('deconnexion') }}">@csrf<button type="submit">Se déconnecter</button></form>
</main></body></html>
