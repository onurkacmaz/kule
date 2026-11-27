<?php

use Features\Monitoring\GetOnCallScheduleIcal\Application\GetOnCallScheduleIcalController;
use Illuminate\Support\Facades\Route;

// Public: calendar applications authenticate with the secret token in the URL.
Route::middleware(['throttle:status-page'])
    ->get('api/v1/public/on-call-schedules/{token}/calendar.ics', GetOnCallScheduleIcalController::class)
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('api.v1.public.on-call-schedules.ical');
