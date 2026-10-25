<?php

use Features\StatusPage\GetStatusPageHistory\Application\GetStatusPageHistoryController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page', 'security.check'])
    ->get('api/v1/public/status-pages/{slug}/history', GetStatusPageHistoryController::class)
    ->where('slug', '[a-z0-9-]{1,60}')
    ->name('api.v1.public.status-pages.history');
