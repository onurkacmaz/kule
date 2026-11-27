<?php

use Features\Monitoring\RotateOnCallIcalToken\Application\RotateOnCallIcalTokenController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->post('api/v1/on-call-schedules/{onCallSchedule}/ical-token', RotateOnCallIcalTokenController::class)
    ->name('api.v1.on-call-schedules.ical-token.rotate');
