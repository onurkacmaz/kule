<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('updates an http monitor and checks it again right away', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['next_check_at' => now()->addHour()]);

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", [
        'name' => 'Renamed',
        'url' => 'https://example.org/status',
        'method' => 'HEAD',
        'expected_status' => 204,
        'interval_seconds' => 60,
    ])->assertOk()
        ->assertJsonPath('data.name', 'Renamed')
        ->assertJsonPath('data.url', 'https://example.org/status')
        ->assertJsonPath('data.method', 'HEAD')
        ->assertJsonPath('data.expected_status', 204)
        ->assertJsonPath('data.interval_seconds', 60);

    expect($monitor->fresh()->next_check_at->lte(now()))->toBeTrue();
});

it('keeps the schedule when only the name changes', function (): void {
    $next = now()->addHour()->startOfSecond();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['next_check_at' => $next]);

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", ['name' => 'Renamed'])->assertOk();

    expect($monitor->fresh()->next_check_at->equalTo($next))->toBeTrue();
});

it('reschedules heartbeat monitors from their last ping', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->heartbeat()->create([
        'interval_seconds' => 3600,
        'last_heartbeat_at' => now()->subMinutes(10),
    ]);

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", [
        'interval_seconds' => 600,
        'heartbeat_grace_seconds' => 120,
        'url' => 'https://ignored.example.com',
    ])->assertOk()->assertJsonPath('data.url', null);

    expect($monitor->fresh()->next_check_at->timestamp)->toBe(now()->subMinutes(10)->addSeconds(720)->timestamp);
});

it('does not reschedule paused monitors', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->paused()->create(['next_check_at' => null]);

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", ['url' => 'https://example.org'])->assertOk();

    expect($monitor->fresh()->next_check_at)->toBeNull();
});

it('keeps a saved browser step secret when the form leaves it blank', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->browser()->create([
        'browser_steps' => [
            ['type' => 'goto', 'name' => 'Open', 'url' => 'https://shop.example.com'],
            ['type' => 'fill', 'name' => 'Password', 'selector' => '#password', 'value' => 'saved-secret', 'secret' => true],
        ],
    ]);

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", [
        'browser_steps' => [
            ['type' => 'goto', 'name' => 'Open', 'url' => 'https://shop.example.com'],
            ['type' => 'fill', 'name' => 'Renamed', 'selector' => '#password', 'value' => '', 'secret' => true],
        ],
    ])->assertOk()
        ->assertJsonPath('data.browser_steps.1.name', 'Renamed')
        ->assertJsonMissingPath('data.browser_steps.1.value')
        ->assertJsonPath('data.browser_steps.1.secret', true);

    $steps = $monitor->fresh()->browser_steps;

    expect($steps[1]['value'])->toBe('saved-secret')
        ->and($steps[1]['secret'])->toBeTrue();
});

it('cannot change the type of a monitor', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", ['type' => 'heartbeat'])->assertOk()->assertJsonPath('data.type', 'http');
});

it('validates updates against the plan', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", ['interval_seconds' => 60, 'url' => 'http://192.168.1.1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['interval_seconds', 'url']);
});

it('cannot update monitors of other organizations', function (): void {
    $foreign = Monitor::factory()->create();

    ($this->api)()->putJson("/api/v1/monitors/{$foreign->id}", ['name' => 'Mine now'])->assertNotFound();

    expect($foreign->fresh()->name)->not->toBe('Mine now');
});

it('requires the monitors.manage permission', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)(MonitoringFixtures::member($this->organization))
        ->putJson("/api/v1/monitors/{$monitor->id}", ['name' => 'Nope'])
        ->assertForbidden();
});
