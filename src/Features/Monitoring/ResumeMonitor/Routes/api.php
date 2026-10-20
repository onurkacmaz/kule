<?php

use Features\Monitoring\ResumeMonitor\Application\ResumeMonitorController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:monitors.manage'])
    ->post('api/v1/monitors/{monitor}/resume', ResumeMonitorController::class)
    ->name('api.v1.monitors.resume');
