<?php
declare(strict_types=1);

use App\Http\Controllers\MotDePasse032Controller as MotDePasse;
use App\Http\Controllers\UtilisateursGroupe032Controller as Utilisateurs;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par Groupe032ServiceProvider avec le groupe « web ».
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:30,1,groupe032'])
    ->prefix('groupe/utilisateurs')->name('groupe032.')->group(function (): void {
        Route::get('/', [Utilisateurs::class, 'index'])->name('utilisateurs');
        Route::post('/', [Utilisateurs::class, 'store'])->name('utilisateurs.store');
        Route::post('/{utilisateur}/etat', [Utilisateurs::class, 'etat'])->whereNumber('utilisateur')->name('utilisateurs.etat');
        Route::post('/{utilisateur}/reinitialiser', [Utilisateurs::class, 'reinitialiser'])->whereNumber('utilisateur')->name('utilisateurs.reinitialiser');
    });

// Changement de son propre mot de passe : accessible aussi aux comptes « lecture groupe » (pas de LectureGroupeSeulement).
Route::middleware(['auth', VerifierMfaFortitude::class, 'throttle:10,1,mdp032'])
    ->prefix('compte/mot-de-passe')->name('compte032.')->group(function (): void {
        Route::get('/', [MotDePasse::class, 'form'])->name('mot-de-passe');
        Route::put('/', [MotDePasse::class, 'maj'])->name('mot-de-passe.maj');
    });
