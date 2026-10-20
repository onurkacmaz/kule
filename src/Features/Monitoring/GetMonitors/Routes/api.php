<?php

use Features\Monitoring\GetMonitors\Application\GetMonitorsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitors', GetMonitorsController::class)
    ->name('api.v1.monitors.index');
