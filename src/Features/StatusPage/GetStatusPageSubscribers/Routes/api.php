<?php

use Features\StatusPage\GetStatusPageSubscribers\Application\GetStatusPageSubscribersController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/status-pages/{statusPage}/subscribers', GetStatusPageSubscribersController::class)
    ->name('api.v1.status-pages.subscribers.index');
