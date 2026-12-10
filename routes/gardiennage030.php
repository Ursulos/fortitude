<?php
declare(strict_types=1);

use App\Http\Controllers\AgentsGarde030Controller as Agents;
use App\Http\Controllers\PostesGarde030Controller as Postes;
use App\Http\Controllers\TableauGarde030Controller as Tableau;
use App\Http\Controllers\VacationsGarde030Controller as Vacations;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Gardiennage030ServiceProvider avec le groupe « web ». Les noms « operations.garde.* » rattachent ces routes au module
// « operations » du commutateur 022 ; mêmes protections que le reste de l'application (les droits fins sont dans AccesGardiennage030).
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('operations/garde')->name('operations.garde.')->group(function (): void {
        Route::get('/', [Tableau::class, 'index'])->name('index');
        Route::get('/rapport', [Tableau::class, 'rapport'])->name('rapport');

        Route::get('/agents', [Agents::class, 'index'])->name('agents');
        Route::get('/agents/nouveau', [Agents::class, 'create'])->name('agents.create');
        Route::post('/agents', [Agents::class, 'store'])->name('agents.store');
        Route::get('/agents/{agent}/modifier', [Agents::class, 'edit'])->whereNumber('agent')->name('agents.edit');
        Route::put('/agents/{agent}', [Agents::class, 'update'])->whereNumber('agent')->name('agents.update');
        Route::post('/agents/{agent}/statut', [Agents::class, 'statut'])->whereNumber('agent')->name('agents.statut');

        Route::get('/postes', [Postes::class, 'index'])->name('postes');
        Route::get('/postes/nouveau', [Postes::class, 'create'])->name('postes.create');
        Route::post('/postes', [Postes::class, 'store'])->name('postes.store');
        Route::get('/postes/{poste}/modifier', [Postes::class, 'edit'])->whereNumber('poste')->name('postes.edit');
        Route::put('/postes/{poste}', [Postes::class, 'update'])->whereNumber('poste')->name('postes.update');
        Route::post('/postes/{poste}/bascule', [Postes::class, 'basculer'])->whereNumber('poste')->name('postes.bascule');

        Route::get('/planning', [Vacations::class, 'planning'])->name('planning');
        Route::post('/vacations', [Vacations::class, 'creer'])->name('vacations.creer');
        Route::post('/vacations/generer', [Vacations::class, 'generer'])->name('vacations.generer');
        Route::post('/vacations/{vacation}/affecter', [Vacations::class, 'affecter'])->whereNumber('vacation')->name('vacations.affecter');
        Route::post('/vacations/{vacation}/arrivee', [Vacations::class, 'arrivee'])->whereNumber('vacation')->name('vacations.arrivee');
        Route::post('/vacations/{vacation}/depart', [Vacations::class, 'depart'])->whereNumber('vacation')->name('vacations.depart');
        Route::post('/vacations/{vacation}/absent', [Vacations::class, 'absent'])->whereNumber('vacation')->name('vacations.absent');
        Route::post('/vacations/{vacation}/annuler', [Vacations::class, 'annuler'])->whereNumber('vacation')->name('vacations.annuler');
    });
