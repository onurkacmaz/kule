<?php

use Features\Monitoring\DeleteEscalationPolicy\Application\DeleteEscalationPolicyController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:alerting.manage'])
    ->delete('api/v1/escalation-policies/{escalationPolicy}', DeleteEscalationPolicyController::class)
    ->name('api.v1.escalation-policies.destroy');
