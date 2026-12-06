<?php

use Features\Auth\SocialLogin\Application\CallbackController;
use Features\Auth\SocialLogin\Application\LinkAccountController;
use Features\Auth\SocialLogin\Application\ProvidersController;
use Features\Auth\SocialLogin\Application\RedirectController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/auth')
    ->middleware('api')
    ->name('api.v1.auth.')
    ->group(function () {
        Route::get('/providers', ProvidersController::class)->name('providers');

        Route::prefix('oauth/link')
            ->name('oauth.link.')
            ->group(function () {
                Route::post('/', [LinkAccountController::class, 'link'])
                    ->middleware('throttle:confirm')
                    ->name('store');
                Route::post('/email-code', [LinkAccountController::class, 'sendEmailCode'])
                    ->middleware('throttle:confirm-email')
                    ->name('email-code');
            });

        Route::prefix('oauth/{provider}')
            ->name('oauth.')
            ->whereIn('provider', ['google', 'github'])
            ->middleware('throttle:oauth')
            ->group(function () {
                Route::post('/redirect', RedirectController::class)->name('redirect');
                Route::post('/callback', CallbackController::class)->name('callback');
            });
    });
