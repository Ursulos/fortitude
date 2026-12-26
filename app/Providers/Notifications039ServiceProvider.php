<?php
declare(strict_types=1);

namespace App\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** Notifications (039) : routes, et envoi des e-mails planifié chaque minute (php artisan schedule:run ou schedule:work). */
final class Notifications039ServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached() && is_file(base_path('routes/notifications039.php'))) {
            Route::middleware('web')->group(base_path('routes/notifications039.php'));
        }
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command('fortitude:notifications-envoyer')->everyMinute()->withoutOverlapping(10);
        });
    }
}
