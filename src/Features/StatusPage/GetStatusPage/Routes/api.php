<?php

use Features\StatusPage\GetStatusPage\Application\GetStatusPageController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/status-pages/{statusPage}', GetStatusPageController::class)
    ->name('api.v1.status-pages.show');
