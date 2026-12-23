<?php
declare(strict_types=1);

use App\Http\Controllers\ExportMainCourante033Controller as Export;
use App\Http\Controllers\SortiesVehicules033Controller as Sorties;
use App\Http\Controllers\VehiculesGarde033Controller as Vehicules;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Gardiennage030ServiceProvider avec le groupe « web ». Mêmes protections et mêmes droits fins (AccesGardiennage030) que 030 et 031.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1,garde033'])
    ->prefix('operations/garde')->name('operations.garde.')->group(function (): void {
        Route::get('/vehicules', [Vehicules::class, 'index'])->name('vehicules');
        Route::get('/vehicules/nouveau', [Vehicules::class, 'create'])->name('vehicules.create');
        Route::post('/vehicules', [Vehicules::class, 'store'])->name('vehicules.store');
        Route::get('/vehicules/{vehicule}/modifier', [Vehicules::class, 'edit'])->whereNumber('vehicule')->name('vehicules.edit');
        Route::put('/vehicules/{vehicule}', [Vehicules::class, 'update'])->whereNumber('vehicule')->name('vehicules.update');
        Route::post('/vehicules/{vehicule}/statut', [Vehicules::class, 'statut'])->whereNumber('vehicule')->name('vehicules.statut');

        Route::get('/sorties', [Sorties::class, 'index'])->name('sorties');
        Route::post('/sorties', [Sorties::class, 'store'])->name('sorties.store');
        Route::post('/sorties/{sortie}/terminer', [Sorties::class, 'terminer'])->whereNumber('sortie')->name('sorties.terminer');
        Route::post('/sorties/{sortie}/annuler', [Sorties::class, 'annuler'])->whereNumber('sortie')->name('sorties.annuler');

        Route::get('/incidents-export', Export::class)->middleware('throttle:10,1,export033')->name('incidents.export');
    });
