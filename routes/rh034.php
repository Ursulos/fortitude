<?php
declare(strict_types=1);

use App\Http\Controllers\CongesRh034Controller as Conges;
use App\Http\Controllers\SalariesRh034Controller as Salaries;
use App\Http\Controllers\TableauRh034Controller as Tableau;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Rh034ServiceProvider avec le groupe « web ». Droits fins : AccesRh034 (membres directs uniquement, jamais par mandat).
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1,rh034'])
    ->prefix('rh')->name('rh.')->group(function (): void {
        Route::get('/', [Tableau::class, 'index'])->name('index');

        Route::get('/salaries', [Salaries::class, 'index'])->name('salaries');
        Route::get('/salaries/nouveau', [Salaries::class, 'create'])->name('salaries.create');
        Route::post('/salaries', [Salaries::class, 'store'])->name('salaries.store');
        Route::get('/salaries/{salarie}/modifier', [Salaries::class, 'edit'])->whereNumber('salarie')->name('salaries.edit');
        Route::put('/salaries/{salarie}', [Salaries::class, 'update'])->whereNumber('salarie')->name('salaries.update');
        Route::post('/salaries/{salarie}/statut', [Salaries::class, 'statut'])->whereNumber('salarie')->name('salaries.statut');

        Route::get('/conges', [Conges::class, 'index'])->name('conges');
        Route::post('/conges', [Conges::class, 'store'])->name('conges.store');
        Route::post('/conges/{conge}/decision', [Conges::class, 'decision'])->whereNumber('conge')->name('conges.decision');
        Route::post('/conges/{conge}/annuler', [Conges::class, 'annuler'])->whereNumber('conge')->name('conges.annuler');
    });
