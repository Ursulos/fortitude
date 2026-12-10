<?php
declare(strict_types=1);

use App\Http\Controllers\IncidentsGarde031Controller as Incidents;
use App\Http\Controllers\RondesGarde031Controller as Rondes;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Gardiennage030ServiceProvider avec le groupe « web ». Mêmes protections et mêmes droits fins (AccesGardiennage030) que la 030.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('operations/garde')->name('operations.garde.')->group(function (): void {
        Route::get('/rondes', [Rondes::class, 'index'])->name('rondes');
        Route::get('/rondes/nouvelle', [Rondes::class, 'create'])->name('rondes.create');
        Route::post('/rondes', [Rondes::class, 'store'])->name('rondes.store');
        Route::get('/rondes/{ronde}/modifier', [Rondes::class, 'edit'])->whereNumber('ronde')->name('rondes.edit');
        Route::put('/rondes/{ronde}', [Rondes::class, 'update'])->whereNumber('ronde')->name('rondes.update');
        Route::post('/rondes/{ronde}/bascule', [Rondes::class, 'basculer'])->whereNumber('ronde')->name('rondes.bascule');
        Route::get('/rondes/{ronde}/saisir', [Rondes::class, 'saisie'])->whereNumber('ronde')->name('rondes.saisie');
        Route::post('/rondes/{ronde}/executions', [Rondes::class, 'executer'])->whereNumber('ronde')->name('rondes.executer');
        Route::get('/executions', [Rondes::class, 'historique'])->name('executions');
        Route::get('/executions/{execution}', [Rondes::class, 'execution'])->whereNumber('execution')->name('executions.show');

        Route::get('/incidents', [Incidents::class, 'index'])->name('incidents');
        Route::post('/incidents', [Incidents::class, 'store'])->name('incidents.store');
        Route::get('/incidents/{incident}', [Incidents::class, 'show'])->whereNumber('incident')->name('incidents.show');
        Route::post('/incidents/{incident}/statut', [Incidents::class, 'statut'])->whereNumber('incident')->name('incidents.statut');
        Route::post('/incidents/{incident}/mesure', [Incidents::class, 'mesure'])->whereNumber('incident')->name('incidents.mesure');
        Route::post('/incidents/{incident}/ticket', [Incidents::class, 'ticket'])->whereNumber('incident')->name('incidents.ticket');
    });
