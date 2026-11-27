<?php

use Features\Monitoring\GetPushConfig\Application\GetPushConfigController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/push/config', GetPushConfigController::class)
    ->name('api.v1.push.config');
