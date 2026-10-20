<?php

use Features\StatusPage\CreateStatusPage\Application\CreateStatusPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage', 'subscription.required', 'quota:status_pages'])
    ->post('api/v1/status-pages', CreateStatusPageController::class)
    ->name('api.v1.status-pages.store');
