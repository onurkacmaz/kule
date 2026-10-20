<?php

use Features\Monitoring\GetIncidents\Application\GetIncidentsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/incidents', GetIncidentsController::class)
    ->name('api.v1.incidents.index');
