<?php

use Features\Monitoring\PostIncidentUpdate\Application\PostIncidentUpdateController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->post('api/v1/incidents/{incident}/updates', PostIncidentUpdateController::class)
    ->name('api.v1.incidents.updates.store');
