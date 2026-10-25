<?php

use Features\Monitoring\CreateOnCallOverride\Application\CreateOnCallOverrideController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->post('api/v1/on-call-schedules/{onCallSchedule}/overrides', CreateOnCallOverrideController::class)
    ->name('api.v1.on-call-schedules.overrides.store');
