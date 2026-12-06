<?php

use Features\Auth\ConfirmIdentity\Application\ConfirmIdentityController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/auth/confirm')
    ->middleware(['api', 'auth:sanctum'])
    ->name('api.v1.auth.confirm.')
    ->group(function () {
        Route::get('/methods', [ConfirmIdentityController::class, 'methods'])
            ->name('methods');

        Route::post('/email-code', [ConfirmIdentityController::class, 'sendEmailCode'])
            ->middleware('throttle:confirm-email')
            ->name('email-code');

        Route::post('/', [ConfirmIdentityController::class, 'confirm'])
            ->middleware('throttle:confirm')
            ->name('store');
    });
