<?php

use Features\Monitoring\DeleteOnCallOverride\Application\DeleteOnCallOverrideController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->delete('api/v1/on-call-schedules/{onCallSchedule}/overrides/{override}', DeleteOnCallOverrideController::class)
    ->name('api.v1.on-call-schedules.overrides.destroy');
