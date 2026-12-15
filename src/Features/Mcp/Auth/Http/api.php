<?php

use Features\Mcp\Auth\Http\OAuthConsentController;
use Features\Mcp\Auth\Http\RequireMcpEnabled;
use Illuminate\Support\Facades\Route;

Route::middleware([RequireMcpEnabled::class, 'auth:sanctum', 'throttle:20,1'])
    ->prefix('api/v1/mcp/oauth/transactions')
    ->name('api.v1.mcp.oauth.')
    ->group(function (): void {
        Route::get('/{transaction}', [OAuthConsentController::class, 'show'])->whereUuid('transaction')->name('show');
        Route::post('/{transaction}/consent', [OAuthConsentController::class, 'decide'])->whereUuid('transaction')->name('consent');
    });
