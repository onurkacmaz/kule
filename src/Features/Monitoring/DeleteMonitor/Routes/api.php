<?php

use Features\Monitoring\DeleteMonitor\Application\DeleteMonitorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->delete('api/v1/monitors/{monitor}', DeleteMonitorController::class)
    ->name('api.v1.monitors.destroy');
