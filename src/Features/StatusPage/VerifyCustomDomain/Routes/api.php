<?php

use Features\StatusPage\VerifyCustomDomain\Application\VerifyCustomDomainController;
use Illuminate\Support\Facades\Route;

// The check queries DNS and the hosting provider: `custom-domain-check` keeps it to a few per minute.
Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage', 'plan.feature:status-page-custom-domain', 'throttle:custom-domain-check'])
    ->post('api/v1/status-pages/{statusPage}/domain/verify', VerifyCustomDomainController::class)
    ->name('api.v1.status-pages.domain.verify');
