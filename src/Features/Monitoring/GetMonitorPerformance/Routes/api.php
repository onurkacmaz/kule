<?php

use Features\Monitoring\GetMonitorPerformance\Application\GetMonitorPerformanceController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitors/{monitor}/performance', GetMonitorPerformanceController::class)
    ->name('api.v1.monitors.performance');
