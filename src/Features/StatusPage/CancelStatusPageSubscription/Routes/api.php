<?php

use Features\StatusPage\CancelStatusPageSubscription\Application\CancelStatusPageSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page', 'security.check'])
    ->delete('api/v1/public/status-page-subscriptions/{token}', CancelStatusPageSubscriptionController::class)
    ->where('token', '[A-Za-z0-9]{40}')
    ->name('api.v1.public.status-page-subscriptions.cancel');
