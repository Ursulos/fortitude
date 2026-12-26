Bonjour {{ $nom }},

Voici ce qui demande votre attention dans Fortitude :

@foreach($elements as $e)
- {{ $e['niveau'] === 3 ? '[URGENT] ' : ($e['niveau'] === 2 ? '[Important] ' : '') }}{{ $e['titre'] }} ({{ $e['societe'] }})
  {{ $e['message'] }}
  {{ $e['url'] }}
@endforeach

Vous recevez ce message parce que les notifications par e-mail sont activées sur votre compte.
Pour les régler ou les désactiver : {{ url('/notifications/preferences') }}
