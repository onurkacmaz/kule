<?php

use Features\Monitoring\PublishPostmortem\Application\PublishPostmortemController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:incidents.manage'])
    ->put('api/v1/incidents/{incident}/postmortem', PublishPostmortemController::class)
    ->name('api.v1.incidents.postmortem');
