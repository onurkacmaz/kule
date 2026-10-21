<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();
});

function probe(array $attributes): CheckResult
{
    return app(MonitorProbe::class)->probe(Monitor::factory()->make(['url' => 'https://status.example.com/health', ...$attributes]));
}

it('is up for a successful response', function (): void {
    Http::fake(['status.example.com/*' => Http::response('ok', 200)]);

    $result = probe([]);

    expect($result->status)->toBe(CheckStatus::UP)
        ->and($result->statusCode)->toBe(200)
        ->and($result->responseTimeMs)->toBeInt()
        ->and($result->error)->toBeNull();

    Http::assertSent(fn (Request $request) => $request->method() === 'GET'
        && $request->hasHeader('User-Agent', config('monitoring.user_agent')));
});

it('uses the configured method', function (): void {
    Http::fake(['status.example.com/*' => Http::response('', 204)]);

    expect(probe(['method' => 'HEAD'])->isUp())->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->method() === 'HEAD');
});

it('is down for error statuses', function (): void {
    Http::fake(['status.example.com/*' => Http::response('Bad gateway', 502)]);

    $result = probe([]);

    expect($result->status)->toBe(CheckStatus::DOWN)
        ->and($result->statusCode)->toBe(502)
        ->and($result->error)->toBe('Unexpected HTTP status 502.');
});

it('reports redirects instead of following them', function (): void {
    Http::fake(['status.example.com/*' => Http::response('', 301, ['Location' => 'http://10.0.0.1/'])]);

    expect(probe([])->isUp())->toBeTrue()
        ->and(probe(['expected_status' => 200])->error)->toBe('Unexpected HTTP status 301.');

    Http::assertSentCount(2);
});

it('matches the expected status exactly', function (): void {
    Http::fake(['status.example.com/*' => Http::response('', 404)]);

    expect(probe(['expected_status' => 404])->isUp())->toBeTrue();
});

it('requires the keyword in the body', function (): void {
    Http::fake(['status.example.com/*' => Http::response('{"status":"degraded"}', 200)]);

    expect(probe(['keyword' => '"status":"degraded"'])->isUp())->toBeTrue()
        ->and(probe(['keyword' => '"status":"ok"'])->error)->toBe('Keyword ""status":"ok"" was not found in the response.');
});

it('is down when the connection fails', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    $result = probe([]);

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toBe('Connection failed: cURL error 28: Operation timed out');
});

it('is down when the request cannot be made', function (): void {
    Http::fake(fn () => throw new RuntimeException('Something unexpected'));

    expect(probe([])->error)->toBe('Request failed: Something unexpected');
});

it('never requests private addresses', function (): void {
    Http::fake();

    expect(probe(['url' => 'http://169.254.169.254/latest/meta-data'])->error)->toBe('The URL is not a public http(s) address.')
        ->and(probe(['url' => null])->isUp())->toBeFalse();

    Http::assertNothingSent();
});

it('reports missed heartbeats', function (): void {
    $monitor = Monitor::factory()->heartbeat()->make(['interval_seconds' => 60]);

    expect(app(MonitorProbe::class)->probe($monitor)->error)->toBe('No heartbeat has been received yet.');

    $monitor->last_heartbeat_at = now()->subHour();

    expect(app(MonitorProbe::class)->probe($monitor)->error)
        ->toBe('No heartbeat received since '.now()->subHour()->toIso8601String().' (expected every 60 seconds).');
});

it('truncates long errors', function (): void {
    Http::fake(fn () => throw new ConnectionException(str_repeat('x', 2000)));

    expect(mb_strlen(probe([])->error))->toBeLessThanOrEqual(500);
});
