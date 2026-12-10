<?php
declare(strict_types=1);

use App\Http\Controllers\MandatsService024Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:30,1'])
    ->prefix('groupe/mandats')->name('mandats024.')->group(function (): void {
        Route::get('/', [MandatsService024Controller::class, 'index'])->name('index');
        Route::post('/', [MandatsService024Controller::class, 'store'])->name('store');
        Route::post('/synchroniser', [MandatsService024Controller::class, 'synchroniser'])->name('synchroniser');
        Route::patch('/utilisateurs/{utilisateur}/appartenance', [MandatsService024Controller::class, 'appartenance'])
            ->whereNumber('utilisateur')->name('appartenance');
        Route::patch('/{mandat}/revoquer', [MandatsService024Controller::class, 'revoquer'])
            ->whereNumber('mandat')->name('revoquer');
    });
