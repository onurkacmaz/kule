<?php

use Features\StatusPage\GetPublicStatusPageByDomain\Application\GetPublicStatusPageByDomainController;
use Illuminate\Support\Facades\Route;

// Public, throttled like the slug endpoint.
Route::middleware(['throttle:status-page', 'security.check'])
    ->get('api/v1/public/status-pages/domains/{domain}', GetPublicStatusPageByDomainController::class)
    ->where('domain', '[A-Za-z0-9.-]{1,253}')
    ->name('api.v1.public.status-pages.domain');
