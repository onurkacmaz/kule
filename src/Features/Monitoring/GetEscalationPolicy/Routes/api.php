<?php

use Features\Monitoring\GetEscalationPolicy\Application\GetEscalationPolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/escalation-policies/{escalationPolicy}', GetEscalationPolicyController::class)
    ->name('api.v1.escalation-policies.show');
