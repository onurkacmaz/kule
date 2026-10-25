<?php

use Features\StatusPage\SubscribeToStatusPage\Application\SubscribeToStatusPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page-subscribe', 'security.check'])
    ->post('api/v1/public/status-pages/{slug}/subscribers', SubscribeToStatusPageController::class)
    ->where('slug', '[a-z0-9-]{1,60}')
    ->name('api.v1.public.status-pages.subscribe');
