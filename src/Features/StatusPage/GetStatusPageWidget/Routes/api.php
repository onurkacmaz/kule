<?php

use Features\StatusPage\GetStatusPageWidget\Application\GetStatusPageWidgetController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page', 'security.check'])
    ->get('api/v1/public/status-pages/{slug}/widget', GetStatusPageWidgetController::class)
    ->where('slug', '[a-z0-9-]{1,60}')
    ->name('api.v1.public.status-pages.widget');
