<?php

use Features\Monitoring\GetEscalationPolicies\Application\GetEscalationPoliciesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/escalation-policies', GetEscalationPoliciesController::class)
    ->name('api.v1.escalation-policies.index');
