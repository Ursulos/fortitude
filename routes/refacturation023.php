<?php
declare(strict_types=1);

use App\Http\Controllers\RefacturationInterne023Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:30,1'])
    ->prefix('groupe/refacturations')->name('refact023.')->group(function (): void {
        Route::get('/', [RefacturationInterne023Controller::class, 'index'])->name('index');
        Route::post('/', [RefacturationInterne023Controller::class, 'store'])->name('store');
        Route::patch('/{refacturation}/annuler', [RefacturationInterne023Controller::class, 'annuler'])
            ->whereNumber('refacturation')->name('annuler');
    });
