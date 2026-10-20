<?php

use Features\Monitoring\CreateMonitor\Application\CreateMonitorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage', 'subscription.required', 'quota:monitors'])
    ->post('api/v1/monitors', CreateMonitorController::class)
    ->name('api.v1.monitors.store');
