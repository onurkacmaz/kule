<?php

use Features\Monitoring\Shared\Support\Inbound\InboundAdapters;
use Features\Monitoring\Shared\Support\Inbound\InboundState;
use Features\Monitoring\Shared\Support\Inbound\InvalidInboundPayload;
use Features\Monitoring\Shared\Support\Inbound\InvalidInboundSignature;
use Illuminate\Http\Request;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->raw = function (string $name): string {
        return (string) file_get_contents(__DIR__.'/../Fixtures/inbound/'.$name.'.json');
    };

    $this->request = function (string $name, array $server = [], ?string $body = null): Request {
        return Request::create('/api/v1/inbound/token', 'POST', [], [], [], array_merge([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $server), $body ?? (string) file_get_contents(__DIR__.'/../Fixtures/inbound/'.$name.'.json'));
    };
});

it('parses a firing sentry metric alert with a valid signature', function (): void {
    $raw = ($this->raw)('sentry-metric-firing');
    $request = ($this->request)('sentry-metric-firing', [
        'HTTP_SENTRY_HOOK_RESOURCE' => 'metric_alert',
        'HTTP_SENTRY_HOOK_SIGNATURE' => hash_hmac('sha256', $raw, 'shared-secret'),
    ], $raw);

    $signal = InboundAdapters::for('sentry')->parse($request, 'shared-secret');

    expect($signal->state)->toBe(InboundState::FIRING)
        ->and($signal->title)->toBe('Alert: Too many errors')
        ->and($signal->detail)->toContain('1000 events in the last 10 minutes');
});

it('parses a resolved sentry metric alert and an issue alert', function (): void {
    $resolvedRaw = ($this->raw)('sentry-metric-resolved');
    $resolved = InboundAdapters::for('sentry')->parse(($this->request)('sentry-metric-resolved', [
        'HTTP_SENTRY_HOOK_RESOURCE' => 'metric_alert',
        'HTTP_SENTRY_HOOK_SIGNATURE' => hash_hmac('sha256', $resolvedRaw, 'shared-secret'),
    ], $resolvedRaw), 'shared-secret');

    $issueRaw = ($this->raw)('sentry-issue-firing');
    $issue = InboundAdapters::for('sentry')->parse(($this->request)('sentry-issue-firing', [
        'HTTP_SENTRY_HOOK_RESOURCE' => 'event_alert',
        'HTTP_SENTRY_HOOK_SIGNATURE' => hash_hmac('sha256', $issueRaw, 'shared-secret'),
    ], $issueRaw), 'shared-secret');

    expect($resolved->state)->toBe(InboundState::RESOLVED)
        ->and($issue->state)->toBe(InboundState::FIRING)
        ->and($issue->title)->toBe('Very Important Alert!')
        ->and($issue->detail)->toContain('ReferenceError: heck is not defined');
});

it('rejects a sentry payload with a bad or missing signature', function (array $server): void {
    expect(fn () => InboundAdapters::for('sentry')->parse(($this->request)('sentry-metric-firing', $server), 'shared-secret'))
        ->toThrow(InvalidInboundSignature::class);
})->with([
    'wrong digest' => [['HTTP_SENTRY_HOOK_SIGNATURE' => hash_hmac('sha256', 'other body', 'shared-secret')]],
    'missing header' => [[]],
]);

it('rejects malformed sentry payloads with a 422 error', function (string $body): void {
    $error = null;

    try {
        InboundAdapters::for('sentry')->parse(($this->request)('sentry-metric-firing', [], $body), null);
    } catch (InvalidInboundPayload $exception) {
        $error = $exception;
    }

    expect($error)->not->toBeNull()->and($error->getCode())->toBe(422);
})->with([
    'unknown action' => ['{"action":"deployed","data":{}}'],
    'not json' => ['not json'],
]);

it('parses firing and resolved grafana alerts from the alerts array', function (): void {
    $adapter = InboundAdapters::for('grafana');

    $firing = $adapter->parse(($this->request)('grafana-firing'), null);
    $resolved = $adapter->parse(($this->request)('grafana-resolved'), null);

    expect($firing->state)->toBe(InboundState::FIRING)
        ->and($firing->title)->toBe('High memory usage')
        ->and($firing->detail)->toContain('high memory usage')
        ->and($resolved->state)->toBe(InboundState::RESOLVED);
});

it('is firing when any grafana alert is firing, whatever the group status says', function (): void {
    $raw = ($this->raw)('grafana-mixed');
    // A stale group status must not resolve an alert that is still firing.
    $body = str_replace('"status": "firing",'."\n".'  "orgId"', '"status": "resolved",'."\n".'  "orgId"', $raw);

    $signal = InboundAdapters::for('grafana')->parse(($this->request)('grafana-mixed', [], $body), null);

    expect($signal->state)->toBe(InboundState::FIRING)
        ->and($signal->title)->toBe('High memory usage');
});

it('verifies grafana signatures, custom headers and basic auth', function (array $server, bool $valid): void {
    $parse = fn () => InboundAdapters::for('grafana')->parse(($this->request)('grafana-firing', $server), 'shared-secret');

    if ($valid) {
        expect($parse()->state)->toBe(InboundState::FIRING);
    } else {
        expect($parse)->toThrow(InvalidInboundSignature::class);
    }
})->with([
    'valid body signature' => [fn () => [
        'HTTP_X_GRAFANA_ALERTING_SIGNATURE' => hash_hmac(
            'sha256',
            (string) file_get_contents(__DIR__.'/../Fixtures/inbound/grafana-firing.json'),
            'shared-secret'
        ),
    ], true],
    'valid timestamped signature' => [function (): array {
        $body = (string) file_get_contents(__DIR__.'/../Fixtures/inbound/grafana-firing.json');

        return [
            'HTTP_X_GRAFANA_ALERTING_TIMESTAMP' => '1700000000',
            'HTTP_X_GRAFANA_ALERTING_SIGNATURE' => hash_hmac('sha256', '1700000000:'.$body, 'shared-secret'),
        ];
    }, true],
    'valid custom header' => [['HTTP_X_KULE_SECRET' => 'shared-secret'], true],
    'valid basic auth' => [['PHP_AUTH_USER' => 'kule', 'PHP_AUTH_PW' => 'shared-secret'], true],
    'bad signature' => [['HTTP_X_GRAFANA_ALERTING_SIGNATURE' => 'deadbeef'], false],
    'bad custom header' => [['HTTP_X_KULE_SECRET' => 'wrong'], false],
    'no credentials' => [[], false],
]);

it('rejects malformed grafana payloads', function (): void {
    expect(fn () => InboundAdapters::for('grafana')->parse(($this->request)('grafana-firing', [], '{"status":"firing"}'), null))
        ->toThrow(InvalidInboundPayload::class);
});

it('parses firing and resolved datadog alerts', function (): void {
    $adapter = InboundAdapters::for('datadog');

    $firing = $adapter->parse(($this->request)('datadog-firing', ['HTTP_X_KULE_SECRET' => 'shared-secret']), 'shared-secret');
    $resolved = $adapter->parse(($this->request)('datadog-resolved', [
        'PHP_AUTH_USER' => 'kule',
        'PHP_AUTH_PW' => 'shared-secret',
    ]), 'shared-secret');

    expect($firing->state)->toBe(InboundState::FIRING)
        ->and($firing->title)->toBe('[Triggered on {host:web-01}] CPU too high')
        ->and($firing->detail)->toContain('system.cpu.user')
        ->and($resolved->state)->toBe(InboundState::RESOLVED);
});

it('rejects datadog alerts without the configured secret', function (): void {
    expect(fn () => InboundAdapters::for('datadog')->parse(($this->request)('datadog-firing'), 'shared-secret'))
        ->toThrow(InvalidInboundSignature::class);
});

it('rejects datadog alerts with an unknown transition', function (): void {
    $body = str_replace('"Triggered"', '"Renegotiated"', ($this->raw)('datadog-firing'));

    expect(fn () => InboundAdapters::for('datadog')->parse(($this->request)('datadog-firing', [], $body), null))
        ->toThrow(InvalidInboundPayload::class);
});

it('parses generic payloads and keeps their text as-is', function (): void {
    $adapter = InboundAdapters::for('generic');

    $firing = $adapter->parse(($this->request)('generic-firing'), null);
    $resolved = $adapter->parse(($this->request)('generic-resolved'), null);
    $aliases = $adapter->parse(($this->request)('generic-firing', [], '{"status":"up","title":"Back","detail":"ok"}'), null);

    expect($firing->state)->toBe(InboundState::FIRING)
        ->and($firing->detail)->toContain('<b>production</b>')
        ->and($resolved->state)->toBe(InboundState::RESOLVED)
        ->and($aliases->state)->toBe(InboundState::RESOLVED);
});

it('rejects malformed generic payloads and unknown providers', function (): void {
    expect(fn () => InboundAdapters::for('generic')->parse(($this->request)('generic-firing', [], '{"status":"maybe"}'), null))
        ->toThrow(InvalidInboundPayload::class)
        ->and(fn () => InboundAdapters::for('pagerduty'))->toThrow(InvalidArgumentException::class);
});
