<?php

use Features\Monitoring\TestNotificationChannel\Application\TestNotificationChannelController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage', 'throttle:notification-channel-test'])
    ->post('api/v1/notification-channels/{notificationChannel}/test', TestNotificationChannelController::class)
    ->name('api.v1.notification-channels.test');
