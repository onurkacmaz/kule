<?php

use Features\Monitoring\DeletePushSubscription\Application\DeletePushSubscriptionController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->delete('api/v1/push-subscriptions/{pushSubscription}', DeletePushSubscriptionController::class)
    ->name('api.v1.push-subscriptions.destroy');
