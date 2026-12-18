<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Télésurveillance (035) : enregistre les routes du module. */
final class Alarmes035ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/alarmes035.php'))) {
            Route::middleware('web')->group(base_path('routes/alarmes035.php'));
        }
    }
}
