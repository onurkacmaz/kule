<?php

use Features\Monitoring\DeleteOnCallSchedule\Application\DeleteOnCallScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->delete('api/v1/on-call-schedules/{onCallSchedule}', DeleteOnCallScheduleController::class)
    ->name('api.v1.on-call-schedules.destroy');
