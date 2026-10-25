<?php

use Features\Monitoring\UpdateNotificationChannel\Application\UpdateNotificationChannelController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->put('api/v1/notification-channels/{notificationChannel}', UpdateNotificationChannelController::class)
    ->name('api.v1.notification-channels.update');
