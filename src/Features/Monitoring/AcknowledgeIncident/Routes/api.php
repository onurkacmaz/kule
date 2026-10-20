<?php

use Features\Monitoring\AcknowledgeIncident\Application\AcknowledgeIncidentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->post('api/v1/incidents/{incident}/acknowledge', AcknowledgeIncidentController::class)
    ->name('api.v1.incidents.acknowledge');
