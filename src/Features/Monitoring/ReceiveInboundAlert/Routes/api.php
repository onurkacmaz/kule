<?php

use Features\Monitoring\ReceiveInboundAlert\Application\ReceiveInboundAlertController;
use Illuminate\Support\Facades\Route;

// Public: called by external alerting tools, authenticated by the token in the
// URL. Like heartbeats, this is not behind `security.check`: providers retry
// from their own fixed addresses and a suspicious body would block them.
Route::middleware(['throttle:inbound'])
    ->any('api/v1/inbound/{token}', ReceiveInboundAlertController::class)
    ->name('api.v1.inbound.receive');
