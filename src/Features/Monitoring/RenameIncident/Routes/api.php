<?php

use Features\Monitoring\RenameIncident\Application\RenameIncidentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->put('api/v1/incidents/{incident}', RenameIncidentController::class)
    ->name('api.v1.incidents.update');
