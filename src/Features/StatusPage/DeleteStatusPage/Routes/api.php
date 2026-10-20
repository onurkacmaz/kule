<?php

use Features\StatusPage\DeleteStatusPage\Application\DeleteStatusPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage'])
    ->delete('api/v1/status-pages/{statusPage}', DeleteStatusPageController::class)
    ->name('api.v1.status-pages.destroy');
