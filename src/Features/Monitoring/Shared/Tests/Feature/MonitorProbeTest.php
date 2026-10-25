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

it('sends the configured headers, body and authentication', function (): void {
    Http::fake(['status.example.com/*' => Http::response('{"ok":true}', 200)]);

    probe([
        'method' => 'POST',
        'request_headers' => ['X-Api-Key' => 'k-123'],
        'request_body' => '{"ping":1}',
        'request_auth' => ['type' => 'bearer', 'token' => 't-456'],
    ]);
    probe(['request_auth' => ['type' => 'basic', 'username' => 'ops', 'password' => 'secret'], 'request_body' => 'ignored']);

    $requests = collect(Http::recorded())->map(fn ($pair) => $pair[0]);

    expect($requests[0]->method())->toBe('POST')
        ->and($requests[0]->header('X-Api-Key'))->toBe(['k-123'])
        ->and($requests[0]->header('Authorization'))->toBe(['Bearer t-456'])
        ->and($requests[0]->header('Content-Type'))->toBe(['application/json'])
        ->and($requests[0]->body())->toBe('{"ping":1}')
        ->and($requests[1]->header('Authorization'))->toBe(['Basic '.base64_encode('ops:secret')])
        ->and($requests[1]->body())->toBe('');
});

it('follows redirects when asked, checking each hop', function (): void {
    Http::fake([
        'status.example.com/health' => Http::response('', 302, ['Location' => '/v2/health']),
        'status.example.com/v2/health' => Http::response('', 301, ['Location' => 'https://www.example.com/up']),
        'www.example.com/up' => Http::response('fine', 200),
        'evil.example.com/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
    ]);

    expect(probe(['follow_redirects' => true, 'keyword' => 'fine'])->isUp())->toBeTrue()
        ->and(probe(['follow_redirects' => true, 'url' => 'https://evil.example.com/x'])->error)->toBe('The URL is not a public http(s) address.');
});

it('checks response assertions', function (array $assertion, bool $up): void {
    Http::fake(['status.example.com/*' => Http::response('{"status":"ok","data":{"items":[{"count":3}]},"healthy":true}', 200, ['Content-Type' => 'application/json'])]);

    expect(probe(['assertions' => [$assertion]])->isUp())->toBe($up);
})->with([
    'json equals' => [['source' => 'json', 'property' => '$.status', 'comparison' => 'equals', 'target' => 'ok'], true],
    'json nested' => [['source' => 'json', 'property' => '$.data.items[0].count', 'comparison' => 'greater_than', 'target' => '2'], true],
    'json bool' => [['source' => 'json', 'property' => 'healthy', 'comparison' => 'equals', 'target' => 'true'], true],
    'json missing' => [['source' => 'json', 'property' => '$.nope', 'comparison' => 'exists'], false],
    'body not contains' => [['source' => 'body', 'comparison' => 'not_contains', 'target' => 'error'], true],
    'body not contains fails' => [['source' => 'body', 'comparison' => 'not_contains', 'target' => 'ok'], false],
    'header' => [['source' => 'header', 'property' => 'content-type', 'comparison' => 'contains', 'target' => 'json'], true],
    'regex' => [['source' => 'body', 'comparison' => 'matches', 'target' => '"count":\d+'], true],
    'response time' => [['source' => 'response_time', 'comparison' => 'less_than', 'target' => '0'], false],
]);

it('describes failed assertions and keeps the response', function (): void {
    Http::fake(['status.example.com/*' => Http::response('{"status":"degraded"}', 200, ['X-Request-Id' => 'abc'])]);

    $result = probe(['assertions' => [['source' => 'json', 'property' => '$.status', 'comparison' => 'equals', 'target' => 'ok']]]);

    expect($result->error)->toBe('Assertion failed: json $.status equals "ok" (got "degraded").')
        ->and($result->responseBody)->toBe('{"status":"degraded"}')
        ->and($result->responseHeaders['X-Request-Id'])->toBe('abc');
});
