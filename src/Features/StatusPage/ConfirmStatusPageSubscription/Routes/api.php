<?php

use Features\StatusPage\ConfirmStatusPageSubscription\Application\ConfirmStatusPageSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:status-page', 'security.check'])
    ->post('api/v1/public/status-page-subscriptions/{token}/confirm', ConfirmStatusPageSubscriptionController::class)
    ->where('token', '[A-Za-z0-9]{40}')
    ->name('api.v1.public.status-page-subscriptions.confirm');
