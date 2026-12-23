<?php
declare(strict_types=1);

use App\Http\Controllers\AbonnesAlarme035Controller as Abonnes;
use App\Http\Controllers\Alarmes035Controller as Alarmes;
use App\Http\Controllers\TableauAlarmes035Controller as Tableau;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Alarmes035ServiceProvider avec le groupe « web ». Préfixe de nom « operations. » : module « Service et opérations » (022).
// Droits fins : AccesAlarmes035.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:120,1,alarmes035'])
    ->prefix('operations/alarmes')->name('operations.alarmes.')->group(function (): void {
        Route::get('/', [Tableau::class, 'index'])->name('index');
        Route::get('/historique', [Alarmes::class, 'historique'])->name('historique');
        Route::get('/nouvelle', [Alarmes::class, 'create'])->name('create');
        Route::post('/', [Alarmes::class, 'store'])->name('store');

        Route::get('/abonnes', [Abonnes::class, 'index'])->name('abonnes');
        Route::get('/abonnes/nouveau', [Abonnes::class, 'create'])->name('abonnes.create');
        Route::post('/abonnes', [Abonnes::class, 'store'])->name('abonnes.store');
        Route::get('/abonnes/{abonne}', [Abonnes::class, 'show'])->whereNumber('abonne')->name('abonnes.show');
        Route::put('/abonnes/{abonne}', [Abonnes::class, 'update'])->whereNumber('abonne')->name('abonnes.update');
        Route::post('/abonnes/{abonne}/statut', [Abonnes::class, 'statut'])->whereNumber('abonne')->name('abonnes.statut');
        Route::post('/abonnes/{abonne}/mot-de-passe', [Abonnes::class, 'definirMotDePasse'])->whereNumber('abonne')->middleware('throttle:10,1,mdp035')->name('abonnes.mot-de-passe');
        Route::post('/abonnes/{abonne}/mot-de-passe/afficher', [Abonnes::class, 'afficherMotDePasse'])->whereNumber('abonne')->middleware('throttle:20,1,mdp035afficher')->name('abonnes.mot-de-passe.afficher');
        Route::post('/abonnes/{abonne}/contacts', [Abonnes::class, 'ajouterContact'])->whereNumber('abonne')->name('abonnes.contacts.store');
        Route::post('/abonnes/{abonne}/contacts/{contact}/etat', [Abonnes::class, 'etatContact'])->whereNumber(['abonne', 'contact'])->name('abonnes.contacts.etat');

        Route::get('/{alarme}', [Alarmes::class, 'show'])->whereNumber('alarme')->name('show');
        Route::post('/{alarme}/prise-en-charge', [Alarmes::class, 'prendre'])->whereNumber('alarme')->name('prise-en-charge');
        Route::post('/{alarme}/actions', [Alarmes::class, 'action'])->whereNumber('alarme')->name('actions');
        Route::post('/{alarme}/cloture', [Alarmes::class, 'cloture'])->whereNumber('alarme')->name('cloture');
    });
