<?php

use Features\Monitoring\GetIncident\Application\GetIncidentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/incidents/{incident}', GetIncidentController::class)
    ->name('api.v1.incidents.show');
