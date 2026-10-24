<?php

use Features\Monitoring\GetNotificationChannel\Application\GetNotificationChannelController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/notification-channels/{notificationChannel}', GetNotificationChannelController::class)
    ->name('api.v1.notification-channels.show');
