<?php

use Features\Monitoring\ImportMonitors\Application\ImportMonitorsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage', 'subscription.required'])
    ->post('api/v1/monitors/import', ImportMonitorsController::class)
    ->name('api.v1.monitors.import');
