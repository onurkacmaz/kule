<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();

    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates an http monitor that is checked on the next run', function (): void {
    $response = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Website',
        'url' => 'https://example.com',
        'keyword' => 'Example Domain',
    ]);

    $response->assertCreated()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.name', 'Website')
        ->assertJsonPath('data.type', 'http')
        ->assertJsonPath('data.method', 'GET')
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.interval_seconds', 300)
        ->assertJsonPath('data.created_by', $this->owner->id)
        ->assertJsonMissingPath('data.heartbeat');

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));

    expect($monitor->organization_id)->toBe($this->organization->id)
        ->and($monitor->next_check_at->lte(now()))->toBeTrue();
});

it('enforces the plan minimum interval', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Too fast',
        'url' => 'https://example.com',
        'interval_seconds' => 60,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['interval_seconds' => 'Your plan allows checks every 300 seconds at most.']);

    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'pro-monthly');

    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Fast enough',
        'url' => 'https://example.com',
        'interval_seconds' => 60,
    ])->assertCreated()->assertJsonPath('data.interval_seconds', 60);
});

it('stops at the plan monitor limit', function (): void {
    Monitor::factory()->count(3)->forOrganization($this->organization)->create();

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Fourth', 'url' => 'https://example.com'])
        ->assertStatus(429)
        ->assertJsonPath('resource', 'monitors')
        ->assertJsonPath('current', 3)
        ->assertJsonPath('limit', 3)
        ->assertJsonPath('upgrade_required', true);
});

it('does not count other organizations or deleted monitors against the limit', function (): void {
    Monitor::factory()->count(3)->create();
    Monitor::factory()->count(2)->forOrganization($this->organization)->create()->each->delete();

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'First', 'url' => 'https://example.com'])
        ->assertCreated();
});

it('rejects urls that point to private networks', function (string $url): void {
    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Internal', 'url' => $url])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('url');
})->with(['http://127.0.0.1/health', 'http://169.254.169.254/latest/meta-data', 'http://10.0.0.5', 'ftp://example.com', 'https://localhost']);

it('validates the payload', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', [
        'type' => 'invalid',
        'method' => 'DELETE',
        'expected_status' => 99,
        'timeout_seconds' => 120,
        'failure_threshold' => 0,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'type', 'method', 'expected_status', 'timeout_seconds', 'failure_threshold']);
});

it('requires heartbeat monitors to be part of the plan', function (): void {
    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Nightly backup', 'type' => 'heartbeat'])
        ->assertStatus(402)
        ->assertJsonPath('upgrade_required', true);

    expect(Monitor::query()->withoutOrganization()->count())->toBe(0);
});

it('creates heartbeat monitors on plans that include them', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'pro-monthly');

    $response = ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Nightly backup',
        'type' => 'heartbeat',
        'url' => 'https://ignored.example.com',
        'interval_seconds' => 86400,
        'heartbeat_grace_seconds' => 600,
        'allowed_ips' => ['203.0.113.10', '198.51.100.0/24'],
    ])->assertCreated()
        ->assertJsonPath('data.type', 'heartbeat')
        ->assertJsonPath('data.url', null)
        ->assertJsonPath('data.failure_threshold', 1)
        ->assertJsonPath('data.heartbeat.grace_seconds', 600)
        ->assertJsonPath('data.heartbeat.allowed_ips', ['203.0.113.10', '198.51.100.0/24']);

    $monitor = Monitor::query()->withoutOrganization()->findOrFail($response->json('data.id'));

    expect($response->json('data.heartbeat.url'))->toEndWith('/api/v1/heartbeats/'.$monitor->heartbeat_token)
        ->and($monitor->next_check_at->timestamp)->toBe(now()->addSeconds(86400 + 600)->timestamp);
});

it('validates heartbeat allow-lists', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'pro-monthly');

    ($this->api)()->postJson('/api/v1/monitors', [
        'name' => 'Cron',
        'type' => 'heartbeat',
        'allowed_ips' => ['not-an-ip', '10.0.0.0/33', '::1/129', '10.0.0.1/x'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['allowed_ips.0', 'allowed_ips.1', 'allowed_ips.2', 'allowed_ips.3']);
});

it('requires the monitors.manage permission', function (): void {
    $member = MonitoringFixtures::member($this->organization);

    ($this->api)($member)->postJson('/api/v1/monitors', ['name' => 'Website', 'url' => 'https://example.com'])
        ->assertForbidden()
        ->assertJsonPath('permission', MonitoringPermissions::MANAGE_MONITORS);

    $operator = MonitoringFixtures::member($this->organization, 'operator', [MonitoringPermissions::MANAGE_MONITORS]);

    ($this->api)($operator)->postJson('/api/v1/monitors', ['name' => 'Website', 'url' => 'https://example.com'])
        ->assertCreated();

    $admin = MonitoringFixtures::member($this->organization, 'admin');

    ($this->api)($admin)->postJson('/api/v1/monitors', ['name' => 'Website 2', 'url' => 'https://example.com'])
        ->assertCreated();
});

it('requires an active subscription', function (): void {
    $this->organization->subscriptions()->delete();

    ($this->api)()->postJson('/api/v1/monitors', ['name' => 'Website', 'url' => 'https://example.com'])
        ->assertStatus(402);
});

it('requires a tenant', function (): void {
    $this->actingAs($this->owner, 'sanctum')
        ->postJson('/api/v1/monitors', ['name' => 'Website', 'url' => 'https://example.com'])
        ->assertForbidden();
});
