<?php

use Features\Monitoring\CreatePushSubscription\Application\CreatePushSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->post('api/v1/push-subscriptions', CreatePushSubscriptionController::class)
    ->name('api.v1.push-subscriptions.store');
