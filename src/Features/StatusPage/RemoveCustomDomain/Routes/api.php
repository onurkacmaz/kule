<?php

use Features\StatusPage\RemoveCustomDomain\Application\RemoveCustomDomainController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage'])
    ->delete('api/v1/status-pages/{statusPage}/domain', RemoveCustomDomainController::class)
    ->name('api.v1.status-pages.domain.destroy');
