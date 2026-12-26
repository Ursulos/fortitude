<?php

use App\Providers\AppServiceProvider;

// Seuls les fournisseurs de services dont la classe existe sont chargés : une livraison non encore appliquée n'empêche pas les autres.
return array_values(array_filter([
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
    \App\Providers\Exploitation028ServiceProvider::class,
    \App\Providers\Groupe032ServiceProvider::class,
    \App\Providers\Rh034ServiceProvider::class,
    \App\Providers\Alarmes035ServiceProvider::class,
    \App\Providers\Apporteurs036ServiceProvider::class,
    \App\Providers\Interventions037ServiceProvider::class,
    \App\Providers\Achats038ServiceProvider::class,
    \App\Providers\Notifications039ServiceProvider::class,
], static fn (string $classe): bool => class_exists($classe)));
