<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Le back-office web a été retiré : le backend n'expose plus que l'API (routes/api.php).
|
*/

Route::get('/', function () {
    return view('welcome');
});

// Retour du client après la page de paiement de l'opérateur (successUrl / errorUrl) : redirige vers l'app
Route::get('payments/return/{reference}/{result}', [App\Http\Controllers\PaymentReturnController::class, 'show'])->name('payments.return');

// Page de paiement de l'opérateur simulé (404 si la simulation est désactivée, et toujours en production).
// Sans CSRF : la page s'ouvre dans la WebView des apps, parfois sans cookies ; la référence aléatoire fait office de secret.
Route::get('payments/simulation/{reference}', [App\Http\Controllers\PaymentSimulationController::class, 'show'])->name('payments.simulation');
Route::post('payments/simulation/{reference}', [App\Http\Controllers\PaymentSimulationController::class, 'complete'])
    ->withoutMiddleware(App\Http\Middleware\VerifyCsrfToken::class);
