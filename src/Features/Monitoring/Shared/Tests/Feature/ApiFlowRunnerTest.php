<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\ApiFlow\ApiFlowRunner;
use Features\Monitoring\Shared\Support\ApiFlow\MissingVariable;
use Features\Monitoring\Shared\Support\ApiFlow\VariableBag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function flowMonitor(array $steps, int $timeoutSeconds = 10): Monitor
{
    return Monitor::factory()->make(['timeout_seconds' => $timeoutSeconds])
        ->forceFill(['steps' => $steps]);
}

it('passes an extracted token from login into the next request', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{"data":{"token":"token-123"}}', 200),
        'api.example.com/profile' => Http::response('{"id":7}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        [
            'name' => 'Login',
            'method' => 'POST',
            'url' => 'https://api.example.com/login',
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"username":"ada"}',
            'extract' => ['name' => 'token', 'from' => 'json', 'path' => '$.data.token'],
            'assertions' => [],
            'expected_status' => 200,
        ],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile',
            'headers' => ['Authorization' => 'Bearer {{token}}'],
            'body' => null,
            'extract' => null,
            'assertions' => [],
            'expected_status' => 200,
        ],
    ]));

    expect($result->isUp())->toBeTrue()
        ->and($result->statusCode)->toBe(200)
        ->and($result->responseTimeMs)->toBeInt()
        ->and($result->steps)->toBe([
            ['name' => 'Login', 'status_code' => 200, 'response_time_ms' => $result->steps[0]['response_time_ms'], 'ok' => true],
            ['name' => 'Get profile', 'status_code' => 200, 'response_time_ms' => $result->steps[1]['response_time_ms'], 'ok' => true],
        ])
        ->and($result->fromRegion('eu')->steps)->toBe($result->steps)
        ->and($result->error)->toBeNull();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->body() === '{"username":"ada"}');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/profile'
        && $request->hasHeader('Authorization', 'Bearer token-123'));
});

it('fails at extraction when a required variable is missing', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        [
            'name' => 'Login',
            'method' => 'POST',
            'url' => 'https://api.example.com/login',
            'extract' => ['name' => 'token', 'from' => 'json', 'path' => '$.token'],
        ],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile',
            'headers' => ['Authorization' => 'Bearer {{token}}'],
        ],
    ]));

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toBe('Step 1 "Login": variable `token` not found.');

    Http::assertSentCount(1);
});

it('rejects a line break in an extracted header value', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{"token":"safe\r\nX-Injected: yes"}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        [
            'name' => 'Login',
            'method' => 'POST',
            'url' => 'https://api.example.com/login',
            'extract' => ['name' => 'token', 'from' => 'json', 'path' => '$.token'],
        ],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile',
            'headers' => ['X-Token' => '{{token}}'],
        ],
    ]));

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toContain('Step 2 "Get profile"')
        ->and($result->error)->toContain('line break');

    Http::assertSentCount(1);
});

it('stops before the next step when the total budget is exhausted', function (): void {
    Http::fake([
        'api.example.com/slow' => function () {
            usleep(1_100_000);

            return Http::response('{}', 200);
        },
        'api.example.com/next' => Http::response('{}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        ['name' => 'Slow', 'method' => 'GET', 'url' => 'https://api.example.com/slow'],
        ['name' => 'Next', 'method' => 'GET', 'url' => 'https://api.example.com/next'],
    ], timeoutSeconds: 1));

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toContain('timed out at step 2')
        ->and($result->responseTimeMs)->toBeGreaterThanOrEqual(1000);

    Http::assertSentCount(1);
});

it('redacts extracted values from a failing response', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{"token":"secret-token"}', 200),
        'api.example.com/profile' => Http::response('token=secret-token', 500, ['X-Trace' => 'secret-token']),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        [
            'name' => 'Login',
            'method' => 'POST',
            'url' => 'https://api.example.com/login',
            'extract' => ['name' => 'token', 'from' => 'json', 'path' => '$.token'],
        ],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile',
            'expected_status' => 200,
        ],
    ]));

    expect($result->isUp())->toBeFalse()
        ->and($result->statusCode)->toBe(500)
        ->and($result->responseBody)->toBe('token=***')
        ->and($result->responseHeaders['X-Trace'])->toBe('***')
        ->and($result->responseBody)->not->toContain('secret-token')
        ->and(json_encode($result->responseHeaders))->not->toContain('secret-token');
});

it('names the failing step for a status failure', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{}', 200),
        'api.example.com/profile' => Http::response('unauthorized', 401),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        ['name' => 'Login', 'method' => 'POST', 'url' => 'https://api.example.com/login'],
        ['name' => 'Get profile', 'method' => 'GET', 'url' => 'https://api.example.com/profile', 'expected_status' => 200],
    ]));

    expect($result->error)->toBe('Step 2 "Get profile": Unexpected HTTP status 401.')
        ->and($result->statusCode)->toBe(401);
});

it('reuses response assertions and names the failing step', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{}', 200),
        'api.example.com/profile' => Http::response('{"status":"degraded"}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        ['name' => 'Login', 'method' => 'POST', 'url' => 'https://api.example.com/login'],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile',
            'assertions' => [
                ['source' => 'json', 'property' => '$.status', 'comparison' => 'equals', 'target' => 'ok'],
            ],
        ],
    ]));

    expect($result->error)->toBe('Step 2 "Get profile": Assertion failed: json $.status equals "ok" (got "degraded").');
});

it('extracts values from headers and regular expression captures', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('request_id=req-42', 200, ['X-Request-Id' => 'req-41']),
        'api.example.com/profile*' => Http::response('{}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        [
            'name' => 'Login',
            'method' => 'POST',
            'url' => 'https://api.example.com/login',
            'extract' => [
                ['name' => 'request_id', 'from' => 'header', 'path' => 'X-Request-Id'],
                ['name' => 'body_id', 'from' => 'body_regex', 'path' => 'request_id=([a-z0-9-]+)'],
            ],
        ],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile?header={{request_id}}&body={{body_id}}',
        ],
    ]));

    expect($result->error)->toBeNull()
        ->and($result->isUp())->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.example.com/profile?header=req-41&body=req-42');
});

it('stops the flow when a later step redirects to a private address', function (): void {
    Http::fake([
        'api.example.com/one' => Http::response('{}', 200),
        'api.example.com/two' => Http::response('{}', 200),
        'api.example.com/three' => Http::response('', 302, ['Location' => 'http://10.0.0.1/private']),
        'api.example.com/four' => Http::response('{}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        ['name' => 'One', 'method' => 'GET', 'url' => 'https://api.example.com/one'],
        ['name' => 'Two', 'method' => 'GET', 'url' => 'https://api.example.com/two'],
        ['name' => 'Three', 'method' => 'GET', 'url' => 'https://api.example.com/three', 'follow_redirects' => true],
        ['name' => 'Four', 'method' => 'GET', 'url' => 'https://api.example.com/four'],
    ]));

    expect($result->error)->toBe('Step 3 "Three": The URL is not a public http(s) address.')
        ->and($result->steps)->toHaveCount(3)
        ->and($result->steps[2]['ok'])->toBeFalse();

    Http::assertSentCount(3);
});

it('redacts extracted values from assertion error messages', function (): void {
    Http::fake([
        'api.example.com/login' => Http::response('{"token":"secret-token"}', 200),
        'api.example.com/profile' => Http::response('{"status":"secret-token"}', 200),
    ]);

    $result = app(ApiFlowRunner::class)->run(flowMonitor([
        [
            'name' => 'Login',
            'method' => 'POST',
            'url' => 'https://api.example.com/login',
            'extract' => ['name' => 'token', 'from' => 'json', 'path' => '$.token'],
        ],
        [
            'name' => 'Get profile',
            'method' => 'GET',
            'url' => 'https://api.example.com/profile',
            'assertions' => [
                ['source' => 'json', 'property' => '$.status', 'comparison' => 'equals', 'target' => 'ok'],
            ],
        ],
    ]));

    expect($result->error)->not->toContain('secret-token')
        ->and($result->error)->toContain('***')
        ->and($result->responseBody)->not->toContain('secret-token')
        ->and($result->steps)->toHaveCount(2)
        ->and($result->steps[1]['ok'])->toBeFalse();
});

it('interpolates variables and reports a missing placeholder', function (): void {
    $bag = new VariableBag(['token' => 'abc123']);

    expect($bag->interpolate('/users/{{token}}?active=true'))->toBe('/users/abc123?active=true');

    try {
        $bag->interpolate('/users/{{missing}}');
        $this->fail('Expected a missing variable error.');
    } catch (MissingVariable $exception) {
        expect($exception->getMessage())->toBe('variable `missing` not found');
    }
});
