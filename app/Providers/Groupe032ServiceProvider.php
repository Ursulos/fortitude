<?php
declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ExigerChangementMotDePasse032;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Livraison 032 : routes des utilisateurs du groupe et obligation de changer un mot de passe temporaire. */
final class Groupe032ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::pushMiddlewareToGroup('web', ExigerChangementMotDePasse032::class);
        if (! $this->app->routesAreCached() && is_file(base_path('routes/groupe032.php'))) {
            Route::middleware('web')->group(base_path('routes/groupe032.php'));
        }
    }
}
