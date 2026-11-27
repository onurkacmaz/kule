<?php

use Features\Monitoring\DraftIncidentPostmortem\Application\DraftIncidentPostmortemController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->post('api/v1/incidents/{incident}/postmortem/draft', DraftIncidentPostmortemController::class)
    ->name('api.v1.incidents.postmortem.draft');
