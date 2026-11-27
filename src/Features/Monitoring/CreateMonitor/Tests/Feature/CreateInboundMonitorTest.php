<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Jobs\CheckMonitorJob;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();

    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates an inbound monitor with a token URL and a write-only secret', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Sentry alerts',
        'type' => 'inbound',
        'inbound_provider' => 'sentry',
        'inbound_secret' => 'hook-secret',
        'allowed_ips' => ['203.0.113.10'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'inbound')
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.failure_threshold', 1)
        ->assertJsonPath('data.inbound.provider', 'sentry')
        ->assertJsonPath('data.inbound.secret_set', true)
        ->assertJsonMissingPath('data.inbound.secret');

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));

    expect($monitor->type)->toBe(MonitorType::INBOUND)
        ->and($monitor->inbound_token)->toHaveLength(64)
        ->and($response->json('data.inbound.url'))->toEndWith('/api/v1/inbound/'.$monitor->inbound_token)
        ->and($monitor->inbound_secret)->toBe('hook-secret')
        ->and($monitor->getRawOriginal('inbound_secret'))->not->toBe('hook-secret');
});

it('requires a supported provider for inbound monitors', function (array $payload, string $field): void {
    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Alerts',
        'type' => 'inbound',
        ...$payload,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(Monitor::query()->withoutOrganization()->count())->toBe(0);
})->with([
    'missing' => [[], 'inbound_provider'],
    'unknown' => [['inbound_provider' => 'pagerduty'], 'inbound_provider'],
]);

it('does not dispatch active checks for inbound monitors', function (): void {
    Queue::fake();

    Monitor::factory()->forOrganization($this->organization)->create([
        'type' => MonitorType::INBOUND,
        'inbound_provider' => 'generic',
        'inbound_token' => str_repeat('a', 64),
        'next_check_at' => now()->subMinute(),
    ]);

    $this->artisan('monitors:dispatch')->expectsOutput('Dispatched 0 check(s).')->assertSuccessful();

    Queue::assertNothingPushed();
});
