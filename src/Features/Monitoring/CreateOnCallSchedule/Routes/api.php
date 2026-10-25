<?php

use Features\Monitoring\CreateOnCallSchedule\Application\CreateOnCallScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->post('api/v1/on-call-schedules', CreateOnCallScheduleController::class)
    ->name('api.v1.on-call-schedules.store');
