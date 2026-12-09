<?php

use Features\Monitoring\GetReportOverview\Application\GetReportOverviewController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/reports/overview', GetReportOverviewController::class)
    ->name('api.v1.reports.overview');
