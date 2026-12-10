<?php
declare(strict_types=1);

use App\Http\Controllers\DevisCommerciaux025Controller as Devis;
use App\Http\Controllers\PipelineGroupe025Controller;
use App\Http\Middleware\LectureGroupeSeulement;
use App\Http\Middleware\VerifierMfaFortitude;
use App\Http\Middleware\VerifierModuleSociete022;
use Illuminate\Support\Facades\Route;

// Chargé par bootstrap/app.php (then:) avec le groupe « web ». Même chaîne que routes/web.php.
// Les noms « commercial.devis.* » rattachent ces routes au module « commercial » du commutateur 022.
Route::middleware(['auth', VerifierMfaFortitude::class, LectureGroupeSeulement::class, VerifierModuleSociete022::class])->group(function (): void {
    Route::middleware('throttle:60,1')->prefix('commercial/devis')->name('commercial.devis.')->group(function (): void {
        Route::get('/', [Devis::class, 'index'])->name('index');
        Route::get('/nouveau', [Devis::class, 'create'])->name('create');
        Route::get('/relances', [Devis::class, 'relances'])->name('relances');
        Route::post('/', [Devis::class, 'store'])->name('store');
        Route::get('/{devis}', [Devis::class, 'show'])->whereNumber('devis')->name('show');
        Route::get('/{devis}/modifier', [Devis::class, 'edit'])->whereNumber('devis')->name('edit');
        Route::put('/{devis}', [Devis::class, 'update'])->whereNumber('devis')->name('update');
        Route::post('/{devis}/envoyer', [Devis::class, 'envoyer'])->whereNumber('devis')->name('envoyer');
        Route::post('/{devis}/accepter', [Devis::class, 'accepter'])->whereNumber('devis')->name('accepter');
        Route::post('/{devis}/refuser', [Devis::class, 'refuser'])->whereNumber('devis')->name('refuser');
        Route::post('/{devis}/annuler', [Devis::class, 'annuler'])->whereNumber('devis')->name('annuler');
        Route::post('/{devis}/dupliquer', [Devis::class, 'dupliquer'])->whereNumber('devis')->name('dupliquer');
        Route::post('/{devis}/attribuer', [Devis::class, 'attribuer'])->whereNumber('devis')->name('attribuer');
        Route::post('/{devis}/relancer', [Devis::class, 'relancer'])->whereNumber('devis')->name('relancer');
        Route::post('/{devis}/convertir', [Devis::class, 'convertir'])->whereNumber('devis')->name('convertir');
        Route::get('/{devis}/imprimer', [Devis::class, 'imprimer'])->whereNumber('devis')->name('imprimer');
    });
    Route::middleware('throttle:30,1')->prefix('groupe/pipeline')->name('pipeline025.')->group(function (): void {
        Route::get('/', [PipelineGroupe025Controller::class, 'index'])->name('index');
    });
});
