<?php

use Features\StatusPage\UpdateStatusPage\Application\UpdateStatusPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage'])
    ->put('api/v1/status-pages/{statusPage}', UpdateStatusPageController::class)
    ->name('api.v1.status-pages.update');
