<?php

use Features\StatusPage\SetCustomDomain\Application\SetCustomDomainController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage', 'plan.feature:status-page-custom-domain'])
    ->put('api/v1/status-pages/{statusPage}/domain', SetCustomDomainController::class)
    ->name('api.v1.status-pages.domain.update');
