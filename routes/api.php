<?php

use App\Http\Controllers\Api\QuoteRequestController;
use App\Http\Controllers\Api\Resident\AccountController;
use App\Http\Controllers\Api\Resident\AuthController;
use App\Http\Controllers\Api\Resident\PaymentProofController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')
    ->middleware(['throttle:60,1', 'external.quote'])
    ->group(function (): void {
        Route::post('/solicitudes-cotizacion', [QuoteRequestController::class, 'store'])
            ->name('api.quote-requests.store');
    });

Route::prefix('v1/resident')
    ->name('api.resident.')
    ->group(function (): void {
        Route::get('/condominios', [AuthController::class, 'condominiums'])->name('condominiums');
        Route::get('/_debug-unit', [AuthController::class, 'debugUnit'])->name('debug-unit');
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:resident-login')
            ->name('login');

        Route::middleware('auth:sanctum')->group(function (): void {
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
            Route::get('/yo', [AuthController::class, 'me'])->name('me');
            Route::get('/cuenta', [AccountController::class, 'show'])->name('account');
            Route::get('/comprobantes', [PaymentProofController::class, 'index'])->name('payment-proofs.index');
            Route::post('/comprobantes', [PaymentProofController::class, 'store'])->name('payment-proofs.store');
        });
    });
