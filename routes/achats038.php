<?php
declare(strict_types=1);

use App\Http\Controllers\DemandesAchat038Controller as Demandes;
use App\Http\Controllers\ReglagesAchats038Controller as Reglages;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use Illuminate\Support\Facades\Route;

// Chargé par Achats038ServiceProvider avec le groupe « web ». Pas de module du commutateur 022 : l'accès se règle par AccesAchats038.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, 'throttle:60,1,achats038'])->prefix('achats')->name('achats.')->group(function (): void {
    Route::get('/', [Demandes::class, 'index'])->name('index');
    Route::get('/nouvelle', [Demandes::class, 'create'])->name('create');
    Route::post('/', [Demandes::class, 'store'])->name('store');

    Route::get('/reglages', [Reglages::class, 'index'])->name('reglages');
    Route::post('/reglages/parametres', [Reglages::class, 'parametres'])->name('reglages.parametres');
    Route::post('/reglages/demandeurs', [Reglages::class, 'ajouter'])->name('reglages.demandeurs');
    Route::post('/reglages/demandeurs/{demandeur}', [Reglages::class, 'changer'])->whereNumber('demandeur')->name('reglages.demandeurs.changer');

    Route::post('/{demande}/approuver', [Demandes::class, 'approuver'])->whereNumber('demande')->name('approuver');
    Route::post('/{demande}/refuser', [Demandes::class, 'refuser'])->whereNumber('demande')->name('refuser');
    Route::post('/{demande}/annuler', [Demandes::class, 'annuler'])->whereNumber('demande')->name('annuler');
    Route::post('/{demande}/acheter', [Demandes::class, 'acheter'])->whereNumber('demande')->name('acheter');
    Route::post('/{demande}/verifier', [Demandes::class, 'verifier'])->whereNumber('demande')->name('verifier');
});
