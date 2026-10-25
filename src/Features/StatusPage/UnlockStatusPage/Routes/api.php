<?php

use Features\StatusPage\UnlockStatusPage\Application\UnlockStatusPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page-unlock', 'security.check'])
    ->post('api/v1/public/status-pages/{slug}/unlock', UnlockStatusPageController::class)
    ->where('slug', '[a-z0-9-]{1,60}')
    ->name('api.v1.public.status-pages.unlock');
