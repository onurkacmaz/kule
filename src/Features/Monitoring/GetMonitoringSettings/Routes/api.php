<?php

use Features\Monitoring\GetMonitoringSettings\Application\GetMonitoringSettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitoring/settings', GetMonitoringSettingsController::class)
    ->name('api.v1.monitoring.settings.show');
