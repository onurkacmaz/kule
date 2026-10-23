<?php

use Features\Monitoring\EditIncidentUpdate\Application\EditIncidentUpdateController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->put('api/v1/incidents/{incident}/updates/{incidentUpdate}', EditIncidentUpdateController::class)
    ->name('api.v1.incidents.updates.update');
