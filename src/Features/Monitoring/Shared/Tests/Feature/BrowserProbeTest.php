<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Support\BrowserRunnerClient;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A browser monitor as the probe receives it. `browser_steps` becomes a real
 * column in the next task; the probe only needs it in memory here.
 */
function browserMonitor(array $attributes = []): Monitor
{
    return Monitor::factory()->make()->forceFill([
        'type' => 'browser',
        'browser_steps' => [
            ['type' => 'goto', 'name' => 'Open', 'url' => 'https://shop.example.com'],
            ['type' => 'fill', 'name' => 'E-mail', 'selector' => '#email', 'value' => 'alice@example.com'],
            ['type' => 'click', 'name' => 'Click Pay', 'selector' => '#pay'],
        ],
        'timeout_seconds' => 30,
        ...$attributes,
    ]);
}

/**
 * What the runner answers for one run.
 *
 * @param  array<string, mixed>  $payload
 */
function runnerResponds(array $payload, int $status = 200): void
{
    Http::fake(['runner.test/run' => Http::response($payload, $status)]);
}

function runnerSteps(): array
{
    return [
        ['name' => 'Open', 'ok' => true, 'ms' => 400],
        ['name' => 'E-mail', 'ok' => true, 'ms' => 30],
        ['name' => 'Click Pay', 'ok' => false, 'ms' => 300, 'error' => 'Could not click "#pay".'],
    ];
}

beforeEach(function (): void {
    config([
        'monitoring.browser.url' => 'http://runner.test',
        'monitoring.browser.token' => 'shared-secret',
    ]);
});

it('is up when the runner completes every step', function (): void {
    runnerResponds([
        'ok' => true,
        'totalMs' => 1600,
        'steps' => [
            ['name' => 'Open', 'ok' => true, 'ms' => 400],
            ['name' => 'E-mail', 'ok' => true, 'ms' => 30],
            ['name' => 'Click Pay', 'ok' => true, 'ms' => 200],
        ],
    ]);

    $result = app(MonitorProbe::class)->probe(browserMonitor());

    expect($result->status)->toBe(CheckStatus::UP)
        ->and($result->statusCode)->toBeNull()
        ->and($result->responseTimeMs)->toBe(1600)
        ->and($result->error)->toBeNull()
        ->and($result->screenshot)->toBeNull();
});

it('reports the failing step with its name', function (): void {
    runnerResponds([
        'ok' => false,
        'totalMs' => 900,
        'steps' => runnerSteps(),
        'failedStep' => 2,
        'screenshot' => base64_encode('fake-png-bytes'),
    ]);

    $result = app(MonitorProbe::class)->probe(browserMonitor());

    expect($result->status)->toBe(CheckStatus::DOWN)
        ->and($result->responseTimeMs)->toBe(900)
        ->and($result->error)->toBe('Step 3 "Click Pay": Could not click "#pay".')
        ->and($result->screenshot)->toBe('fake-png-bytes');
});

it('names an unnamed failing step by its position only', function (): void {
    runnerResponds([
        'ok' => false,
        'totalMs' => 400,
        'steps' => [
            ['name' => 'Open', 'ok' => true, 'ms' => 400],
            ['name' => 'Step 2', 'ok' => false, 'ms' => 10, 'error' => 'The text "Welcome" was not found.'],
        ],
        'failedStep' => 1,
    ]);

    $monitor = browserMonitor(['browser_steps' => [
        ['type' => 'goto', 'url' => 'https://shop.example.com'],
        ['type' => 'expect_text', 'text' => 'Welcome'],
    ]]);

    expect(app(MonitorProbe::class)->probe($monitor)->error)->toBe('Step 2: The text "Welcome" was not found.');
});

it('sends the bearer token, the steps and the timeout', function (): void {
    runnerResponds(['ok' => true, 'totalMs' => 100, 'steps' => []]);

    app(MonitorProbe::class)->probe(browserMonitor(['timeout_seconds' => 20]));

    Http::assertSent(function (Request $request): bool {
        $body = $request->data();

        return $request->hasHeader('Authorization', 'Bearer shared-secret')
            && $body['timeoutMs'] === 20000
            && $body['steps'][0]['type'] === 'goto'
            && $body['steps'][2]['selector'] === '#pay';
    });
});

it('does not treat a broken runner as the site being down', function (): void {
    runnerResponds(['error' => 'boom'], 500);

    $result = app(MonitorProbe::class)->probe(browserMonitor());

    expect($result->status)->toBe(CheckStatus::UNKNOWN)
        ->and($result->error)->toContain('browser runner')
        ->and($result->screenshot)->toBeNull();
});

it('does not treat a runner timeout as the site being down', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

    $result = app(MonitorProbe::class)->probe(browserMonitor());

    expect($result->status)->toBe(CheckStatus::UNKNOWN)
        ->and($result->error)->toContain('browser runner');
});

it('does not treat a malformed runner answer as the site being down', function (): void {
    Http::fake(['runner.test/run' => Http::response('not json', 200)]);

    $result = app(MonitorProbe::class)->probe(browserMonitor());

    expect($result->status)->toBe(CheckStatus::UNKNOWN);
});

it('sends nothing when the runner is not configured', function (): void {
    config(['monitoring.browser.url' => null]);

    Http::fake();

    $result = app(MonitorProbe::class)->probe(browserMonitor());

    expect($result->status)->toBe(CheckStatus::UNKNOWN)
        ->and($result->error)->toContain('not configured');

    Http::assertNothingSent();
});

it('knows whether the browser runner is available', function (): void {
    expect(BrowserRunnerClient::available())->toBeTrue();

    config(['monitoring.browser.url' => '']);

    expect(BrowserRunnerClient::available())->toBeFalse();
});

it('refuses a run without steps', function (): void {
    $monitor = browserMonitor(['browser_steps' => null]);

    $result = app(MonitorProbe::class)->probe($monitor);

    expect($result->status)->toBe(CheckStatus::DOWN)
        ->and($result->error)->toBe('The check has no steps.');

    Http::assertNothingSent();
});
