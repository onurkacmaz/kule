<?php

use Features\Monitoring\GetCheckScreenshot\Application\GetCheckScreenshotController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/monitors/{monitor}/checks/{check}/screenshot', GetCheckScreenshotController::class)
    ->name('api.v1.monitors.checks.screenshot');
