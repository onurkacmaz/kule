<?php

use Features\StatusPage\DeleteStatusPageSubscriber\Application\DeleteStatusPageSubscriberController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit', 'tenant.permission:status-pages.manage'])
    ->delete('api/v1/status-pages/{statusPage}/subscribers/{subscriber}', DeleteStatusPageSubscriberController::class)
    ->name('api.v1.status-pages.subscribers.destroy');
