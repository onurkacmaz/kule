<?php

use Features\Monitoring\DeleteIncidentUpdate\Application\DeleteIncidentUpdateController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->delete('api/v1/incidents/{incident}/updates/{incidentUpdate}', DeleteIncidentUpdateController::class)
    ->name('api.v1.incidents.updates.destroy');
