<?php

use Features\StatusPage\GetStatusPageBadge\Application\GetStatusPageBadgeController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page-badge'])
    ->get('api/v1/public/status-pages/{slug}/badge.svg', GetStatusPageBadgeController::class)
    ->where('slug', '[a-z0-9-]{1,60}')
    ->name('api.v1.public.status-pages.badge');
