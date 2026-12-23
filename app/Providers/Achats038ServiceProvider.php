<?php
declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ConfinerDemandeur038;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Demandes d'achat (038) : routes du module et confinement des comptes demandeurs. */
final class Achats038ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::pushMiddlewareToGroup('web', ConfinerDemandeur038::class);
        if (! $this->app->routesAreCached() && is_file(base_path('routes/achats038.php'))) {
            Route::middleware('web')->group(base_path('routes/achats038.php'));
        }
    }
}
