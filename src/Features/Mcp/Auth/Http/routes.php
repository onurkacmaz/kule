<?php

use Features\Mcp\Auth\Http\OAuthAuthorizationController;
use Features\Mcp\Auth\Http\OAuthTokenController;
use Features\Mcp\Auth\Http\RequireMcpBearer;
use Features\Mcp\Auth\Http\RequireMcpEnabled;
use Features\Mcp\Servers\KuleServer;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::domain(parse_url(config('kule-mcp.origin'), PHP_URL_HOST))
    ->middleware(RequireMcpEnabled::class)
    ->group(function (): void {
        Route::middleware('throttle:30,1')->group(fn () => Mcp::oauthRoutes());

        Route::get('/oauth/authorize', [OAuthAuthorizationController::class, 'start'])
            ->middleware([EncryptCookies::class, 'throttle:20,1'])
            ->name('passport.authorizations.authorize');

        Route::post('/oauth/mcp/complete', [OAuthAuthorizationController::class, 'complete'])
            ->middleware([EncryptCookies::class, 'throttle:20,1'])
            ->name('mcp.oauth.complete');

        Route::post('/oauth/token', OAuthTokenController::class)
            ->middleware('throttle:30,1')
            ->name('passport.token');

        Mcp::web('/mcp', KuleServer::class)->middleware(RequireMcpBearer::class)->name('mcp.kule');
    });
