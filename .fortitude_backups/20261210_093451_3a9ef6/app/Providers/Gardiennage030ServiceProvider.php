<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Gardiennage (030) : enregistre les routes du module sans toucher au bootstrap de l'application. */
final class Gardiennage030ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/gardiennage030.php'))) {
            Route::middleware('web')->group(base_path('routes/gardiennage030.php'));
        }
    }
}
