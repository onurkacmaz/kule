<?php

use Features\Monitoring\CreateMaintenanceWindow\Application\CreateMaintenanceWindowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->post('api/v1/maintenance-windows', CreateMaintenanceWindowController::class)
    ->name('api.v1.maintenance-windows.store');
