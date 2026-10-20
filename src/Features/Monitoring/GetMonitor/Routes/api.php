<?php

use Features\Monitoring\GetMonitor\Application\GetMonitorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitors/{monitor}', GetMonitorController::class)
    ->name('api.v1.monitors.show');
