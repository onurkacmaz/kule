<?php

use Features\Monitoring\GetNotificationChannels\Application\GetNotificationChannelsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/notification-channels', GetNotificationChannelsController::class)
    ->name('api.v1.notification-channels.index');
