<?php

use Features\Auth\Passkeys\Application\AssertionOptionsController;
use Features\Auth\Passkeys\Application\DeletePasskeyController;
use Features\Auth\Passkeys\Application\PasskeyLoginController;
use Features\Auth\Passkeys\Application\RegistrationOptionsController;
use Features\Auth\Passkeys\Application\StorePasskeyController;
use Features\Auth\Passkeys\Application\UpdatePasskeyController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/auth/passkeys')
    ->middleware('api')
    ->name('api.v1.auth.passkeys.')
    ->group(function () {
        Route::post('/assertion-options', AssertionOptionsController::class)
            ->middleware('throttle:passkey-options')
            ->name('assertion-options');
        Route::post('/login', PasskeyLoginController::class)
            ->middleware('throttle:auth')
            ->name('login');

        Route::middleware('auth:sanctum')->group(function () {
            Route::middleware(['verified', 'identity.confirmed'])->group(function () {
                Route::post('/registration-options', RegistrationOptionsController::class)->name('registration-options');
                Route::post('/', StorePasskeyController::class)->name('store');
            });

            Route::patch('/{passkey}', UpdatePasskeyController::class)->whereUuid('passkey')->name('update');
            Route::delete('/{passkey}', DeletePasskeyController::class)
                ->whereUuid('passkey')
                ->middleware('identity.confirmed')
                ->name('destroy');
        });
    });
