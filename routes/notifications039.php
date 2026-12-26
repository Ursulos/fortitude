<?php
declare(strict_types=1);

use App\Http\Controllers\NotificationsController039 as Notifications;
use App\Http\Middleware\VerifierMfaFortitude;
use Illuminate\Support\Facades\Route;

// Chargé par Notifications039ServiceProvider avec le groupe « web ». Accessible à tout compte connecté, y compris les demandeurs d'achat.
Route::middleware(['auth', VerifierMfaFortitude::class, 'throttle:120,1,notif039'])->prefix('notifications')->name('notifications.')->group(function (): void {
    Route::get('/', [Notifications::class, 'index'])->name('index');
    Route::get('/compteur', [Notifications::class, 'compteur'])->name('compteur');
    Route::post('/lire', [Notifications::class, 'lire'])->name('lire');
    Route::post('/tout-lire', [Notifications::class, 'toutLire'])->name('tout-lire');
    Route::get('/preferences', [Notifications::class, 'preferences'])->name('preferences');
    Route::post('/preferences', [Notifications::class, 'enregistrerPreferences'])->name('preferences.enregistrer');
});
