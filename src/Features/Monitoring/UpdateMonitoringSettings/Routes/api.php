<?php

use Features\Monitoring\UpdateMonitoringSettings\Application\UpdateMonitoringSettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.role:admin'])
    ->put('api/v1/monitoring/settings', UpdateMonitoringSettingsController::class)
    ->name('api.v1.monitoring.settings.update');
