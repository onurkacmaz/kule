<?php

use Features\Monitoring\UpdateMaintenanceWindow\Application\UpdateMaintenanceWindowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->put('api/v1/maintenance-windows/{maintenanceWindow}', UpdateMaintenanceWindowController::class)
    ->name('api.v1.maintenance-windows.update');
