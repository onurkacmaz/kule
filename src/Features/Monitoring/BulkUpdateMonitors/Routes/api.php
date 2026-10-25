<?php

use Features\Monitoring\BulkUpdateMonitors\Application\BulkUpdateMonitorsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->post('api/v1/monitors/bulk', BulkUpdateMonitorsController::class)
    ->name('api.v1.monitors.bulk');
