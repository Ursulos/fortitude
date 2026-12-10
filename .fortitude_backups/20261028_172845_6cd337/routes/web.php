<?php
declare(strict_types=1);
use App\Http\Controllers\Auth\ConnexionController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\SocieteController;
use App\Support\SocieteActive;
use Illuminate\Support\Facades\Route;
Route::get('/connexion',[ConnexionController::class,'form'])->name('connexion')->middleware('guest');
Route::post('/connexion',[ConnexionController::class,'connexion'])->middleware('guest');
Route::post('/deconnexion',[ConnexionController::class,'deconnexion'])->name('deconnexion')->middleware('auth');
Route::middleware('auth')->group(function(): void {
    Route::get('/',function() {
        SocieteActive::id(auth()->user());
        return view('dashboard');
    })->name('tableau-de-bord');
    Route::post('/societe',[SocieteController::class,'changer'])->name('societe.changer');
    // ROUTES-CLIENTS
    Route::get('/clients',[ClientController::class,'index'])->name('clients.index');
    Route::get('/clients/{client}',[ClientController::class,'show'])->name('clients.show');
    // ROUTES-FACTURES
    // ROUTES-RECOUVREMENT
});
