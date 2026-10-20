<?php

use Features\Monitoring\GetMonitorChecks\Application\GetMonitorChecksController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitors/{monitor}/checks', GetMonitorChecksController::class)
    ->name('api.v1.monitors.checks');
