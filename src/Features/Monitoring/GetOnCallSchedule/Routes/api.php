<?php

use Features\Monitoring\GetOnCallSchedule\Application\GetOnCallScheduleController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/on-call-schedules/{onCallSchedule}', GetOnCallScheduleController::class)
    ->name('api.v1.on-call-schedules.show');
