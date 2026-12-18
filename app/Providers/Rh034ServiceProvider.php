<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Ressources humaines (034) : enregistre les routes du module. */
final class Rh034ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/rh034.php'))) {
            Route::middleware('web')->group(base_path('routes/rh034.php'));
        }
    }
}
