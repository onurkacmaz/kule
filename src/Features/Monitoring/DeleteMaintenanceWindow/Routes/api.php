<?php

use Features\Monitoring\DeleteMaintenanceWindow\Application\DeleteMaintenanceWindowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->delete('api/v1/maintenance-windows/{maintenanceWindow}', DeleteMaintenanceWindowController::class)
    ->name('api.v1.maintenance-windows.destroy');
