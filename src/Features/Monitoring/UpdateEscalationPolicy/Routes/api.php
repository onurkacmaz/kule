<?php

use Features\Monitoring\UpdateEscalationPolicy\Application\UpdateEscalationPolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->put('api/v1/escalation-policies/{escalationPolicy}', UpdateEscalationPolicyController::class)
    ->name('api.v1.escalation-policies.update');
