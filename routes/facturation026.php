<?php
declare(strict_types=1);

use App\Http\Controllers\FacturationDevis026Controller as Facturation;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:). Le chemin « /facturation/devis » évite tout conflit avec « /factures/{facture} » ;
// les noms « factures.devis.* » rattachent ces routes au module « facturation » du commutateur 022.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class, 'throttle:60,1'])
    ->prefix('facturation/devis')->name('factures.devis.')->group(function (): void {
        Route::get('/', [Facturation::class, 'index'])->name('index');
        Route::get('/{devis}/nouvelle', [Facturation::class, 'create'])->whereNumber('devis')->name('create');
        Route::post('/{devis}', [Facturation::class, 'store'])->whereNumber('devis')->name('store');
    });
