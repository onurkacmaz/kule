<?php

use Features\Monitoring\PauseMonitor\Application\PauseMonitorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->post('api/v1/monitors/{monitor}/pause', PauseMonitorController::class)
    ->name('api.v1.monitors.pause');
