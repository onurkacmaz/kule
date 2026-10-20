<?php

use Features\Monitoring\GetMonitoringUsage\Application\GetMonitoringUsageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitoring/usage', GetMonitoringUsageController::class)
    ->name('api.v1.monitoring.usage');
