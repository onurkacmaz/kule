<?php

use Features\Monitoring\GetMaintenanceWindow\Application\GetMaintenanceWindowController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/maintenance-windows/{maintenanceWindow}', GetMaintenanceWindowController::class)
    ->name('api.v1.maintenance-windows.show');
