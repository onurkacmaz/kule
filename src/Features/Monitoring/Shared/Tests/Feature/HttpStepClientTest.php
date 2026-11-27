<?php

use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\HttpStepClient;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

it('refuses a private address before sending a request', function (): void {
    Http::fake();

    $result = app(HttpStepClient::class)->send([
        'method' => 'GET',
        'url' => 'http://169.254.169.254/latest/meta-data',
        'headers' => [],
        'body' => null,
        'auth' => null,
        'follow_redirects' => true,
    ], 10);

    expect($result)->toBeInstanceOf(CheckResult::class)
        ->and($result->isUp())->toBeFalse()
        ->and($result->error)->toBe('The URL is not a public http(s) address.');

    Http::assertNothingSent();
});

it('refuses a redirect hop to a private address', function (): void {
    Http::fake([
        'status.example.com/start' => Http::response('', 302, ['Location' => 'http://10.0.0.1/private']),
    ]);

    $result = app(HttpStepClient::class)->send([
        'method' => 'GET',
        'url' => 'https://status.example.com/start',
        'headers' => [],
        'body' => null,
        'auth' => null,
        'follow_redirects' => true,
    ], 10);

    expect($result)->toBeInstanceOf(CheckResult::class)
        ->and($result->error)->toBe('The URL is not a public http(s) address.');

    Http::assertSentCount(1);
});

it('turns a POST into a GET after a 303 redirect', function (): void {
    Http::fake([
        'status.example.com/start' => Http::response('', 303, ['Location' => '/next']),
        'status.example.com/next' => Http::response('done', 200),
    ]);

    $result = app(HttpStepClient::class)->send([
        'method' => 'POST',
        'url' => 'https://status.example.com/start',
        'headers' => ['Content-Type' => 'application/json'],
        'body' => '{"name":"Ada"}',
        'auth' => null,
        'follow_redirects' => true,
    ], 10);

    expect($result)->toBeInstanceOf(Response::class)
        ->and($result->status())->toBe(200)
        ->and($result->body())->toBe('done');

    $requests = collect(Http::recorded())->map(fn (array $pair) => $pair[0]);

    expect($requests)->toHaveCount(2)
        ->and($requests[0]->method())->toBe('POST')
        ->and($requests[0]->body())->toBe('{"name":"Ada"}')
        ->and($requests[1]->method())->toBe('GET')
        ->and($requests[1]->body())->toBe('');

    Http::assertSent(fn (Request $request) => $request->method() === 'GET');
});
