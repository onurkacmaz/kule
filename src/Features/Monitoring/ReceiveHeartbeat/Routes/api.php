<?php

use Features\Monitoring\ReceiveHeartbeat\Application\ReceiveHeartbeatController;
use Illuminate\Support\Facades\Route;

// Public: called by the customer's cron jobs, authenticated by the token.
// Not behind `security.check`: a busy job server would exceed its request
// rate, and even without the rate check (`security.check:0`) a suspicious
// looking body would count towards blocking the server's IP for a day.
Route::middleware(['throttle:heartbeat'])
    ->match(['GET', 'POST', 'HEAD'], 'api/v1/heartbeats/{token}', ReceiveHeartbeatController::class)
    ->name('api.v1.heartbeats.store');
