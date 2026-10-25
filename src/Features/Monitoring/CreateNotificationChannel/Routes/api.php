<?php

use Features\Monitoring\CreateNotificationChannel\Application\CreateNotificationChannelController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage', 'subscription.required', 'limit:notification_channels'])
    ->post('api/v1/notification-channels', CreateNotificationChannelController::class)
    ->name('api.v1.notification-channels.store');
