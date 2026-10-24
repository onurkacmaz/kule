<?php

use Features\Monitoring\CreateEscalationPolicy\Application\CreateEscalationPolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->post('api/v1/escalation-policies', CreateEscalationPolicyController::class)
    ->name('api.v1.escalation-policies.store');
