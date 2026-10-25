<?php

use Features\Monitoring\GetSlaReport\Application\GetSlaReportController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'tenant.context', 'tenant.required', 'rate.limit'])
    ->get('api/v1/reports/sla', GetSlaReportController::class)
    ->name('api.v1.reports.sla');
