<?php

use Features\Monitoring\GetMonitorUptime\Application\GetMonitorUptimeController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitors/{monitor}/uptime', GetMonitorUptimeController::class)
    ->name('api.v1.monitors.uptime');
