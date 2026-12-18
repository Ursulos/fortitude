<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    \App\Providers\Gardiennage030ServiceProvider::class,
    \App\Providers\Exploitation028ServiceProvider::class,
    \App\Providers\Groupe032ServiceProvider::class,
    \App\Providers\Rh034ServiceProvider::class,
    \App\Providers\Alarmes035ServiceProvider::class,
];
