<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Infrastructure\Health\PingSelfHeartbeat;

it('pings the configured heartbeat URL', function () {
    config(['services.self_monitoring.heartbeat_url' => 'https://api.kule.test/api/v1/heartbeats/abc']);
    Http::fake();

    (new PingSelfHeartbeat)->handle();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.kule.test/api/v1/heartbeats/abc');
});

it('sends nothing when no heartbeat URL is configured', function () {
    config(['services.self_monitoring.heartbeat_url' => null]);
    Http::fake();

    (new PingSelfHeartbeat)->handle();

    Http::assertNothingSent();
});
