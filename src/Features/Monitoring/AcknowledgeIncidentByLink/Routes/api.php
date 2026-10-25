<?php

use Features\Monitoring\AcknowledgeIncidentByLink\Application\AcknowledgeIncidentByLinkController;
use Illuminate\Support\Facades\Route;

// Public: the link in outage alerts, authenticated by its signed token.
Route::middleware(['throttle:incident-acknowledgement-link', 'security.check'])
    ->match(['GET', 'POST'], 'api/v1/public/incident-acknowledgements/{token}', AcknowledgeIncidentByLinkController::class)
    ->where('token', '[0-9a-fA-F-]{36}\.[0-9a-f]{40}')
    ->name('api.v1.public.incident-acknowledgements');
