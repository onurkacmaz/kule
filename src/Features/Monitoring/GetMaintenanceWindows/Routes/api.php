<?php

use Features\Monitoring\GetMaintenanceWindows\Application\GetMaintenanceWindowsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/maintenance-windows', GetMaintenanceWindowsController::class)
    ->name('api.v1.maintenance-windows.index');
