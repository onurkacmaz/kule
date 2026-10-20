<?php

use Features\StatusPage\GetStatusPages\Application\GetStatusPagesController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/status-pages', GetStatusPagesController::class)
    ->name('api.v1.status-pages.index');
