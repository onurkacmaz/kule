<?php

use Features\Monitoring\GetOnCallSchedules\Application\GetOnCallSchedulesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/on-call-schedules', GetOnCallSchedulesController::class)
    ->name('api.v1.on-call-schedules.index');
