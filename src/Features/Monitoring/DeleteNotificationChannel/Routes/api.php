<?php

use Features\Monitoring\DeleteNotificationChannel\Application\DeleteNotificationChannelController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->delete('api/v1/notification-channels/{notificationChannel}', DeleteNotificationChannelController::class)
    ->name('api.v1.notification-channels.destroy');
