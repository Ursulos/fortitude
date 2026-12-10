<!doctype html>
<html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Codes de récupération — Fortitude</title><link rel="stylesheet" href="/css/fortitude.css"></head>
<body class="login"><main class="login-card" style="max-width:560px">
<h1>Codes de récupération</h1>
<p><strong>Conservez ces huit codes dans un gestionnaire de mots de passe sécurisé.</strong> Ils ne seront plus affichés. Chaque code ne sert qu'une fois.</p>
<ul>@foreach($codes as $code)<li><code>{{ $code }}</code></li>@endforeach</ul>
<p>En cas de perte de l'application d'authentification et de tous les codes, demandez une procédure de récupération à l'administrateur habilité.</p>
<a href="{{ route('tableau-de-bord') }}">Accéder au tableau de bord</a>
</main></body></html>
