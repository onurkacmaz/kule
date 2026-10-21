<?php

use Features\StatusPage\GetPublicStatusPage\Application\GetPublicStatusPageController;
use Illuminate\Support\Facades\Route;

// Public. The throttle is stricter than `security.check` (100 requests per
// minute by default) so visitors are slowed down before they could be blocked.
Route::middleware(['throttle:status-page', 'security.check'])
    ->get('api/v1/public/status-pages/{slug}', GetPublicStatusPageController::class)
    ->where('slug', '[a-z0-9-]{1,60}')
    ->name('api.v1.public.status-pages.show');
