<?php

use Features\Monitoring\UpdateOnCallSchedule\Application\UpdateOnCallScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->put('api/v1/on-call-schedules/{onCallSchedule}', UpdateOnCallScheduleController::class)
    ->name('api.v1.on-call-schedules.update');
