<?php

use Features\Monitoring\UpdateMonitor\Application\UpdateMonitorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->put('api/v1/monitors/{monitor}', UpdateMonitorController::class)
    ->name('api.v1.monitors.update');
