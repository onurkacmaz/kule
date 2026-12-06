<?php

use Features\Auth\SignInMethods\Application\DisconnectProviderController;
use Features\Auth\SignInMethods\Application\SignInMethodsController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/auth')
    ->middleware(['api', 'auth:sanctum'])
    ->name('api.v1.auth.')
    ->group(function () {
        Route::get('/sign-in-methods', SignInMethodsController::class)->name('sign-in-methods');

        Route::delete('/oauth/{provider}', DisconnectProviderController::class)
            ->whereIn('provider', ['google', 'github'])
            ->middleware('identity.confirmed')
            ->name('oauth.disconnect');
    });
