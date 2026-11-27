<?php

use Features\Monitoring\GetOnCallIcalLink\Application\GetOnCallIcalLinkController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->get('api/v1/on-call-schedules/{onCallSchedule}/ical-token', GetOnCallIcalLinkController::class)
    ->name('api.v1.on-call-schedules.ical-token.show');
