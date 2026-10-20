<?php

use Features\Monitoring\ReceiveHeartbeat\Application\ReceiveHeartbeatController;
use Illuminate\Support\Facades\Route;

// Public: called by the customer's cron jobs, authenticated by the token.
// Not behind `security.check`: its fixed 100 requests/minute per IP would
// block a busy job server for a whole day.
Route::middleware(['throttle:heartbeat'])
    ->match(['GET', 'POST', 'HEAD'], 'api/v1/heartbeats/{token}', ReceiveHeartbeatController::class)
    ->name('api.v1.heartbeats.store');
