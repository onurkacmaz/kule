<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $this->api = fn () => $this->actingAs(MonitoringFixtures::member($this->organization), 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('lists the check history newest first', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)->create(['checked_at' => now()->subMinutes(10), 'response_time_ms' => 120]);
    MonitorCheck::factory()->forMonitor($this->monitor)->failed('Connection timed out')->create(['checked_at' => now()->subMinutes(5)]);
    MonitorCheck::factory()->create();

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.status', 'down')
        ->assertJsonPath('data.0.error', 'Connection timed out')
        ->assertJsonPath('data.1.status', 'up')
        ->assertJsonPath('data.1.status_code', 200)
        ->assertJsonPath('data.1.response_time_ms', 120);
});

it('returns per-step timings for an api flow check', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)->create([
        'steps' => [
            ['name' => 'Login', 'status_code' => 200, 'response_time_ms' => 120, 'ok' => true],
            ['name' => 'Get profile', 'status_code' => 401, 'response_time_ms' => 85, 'ok' => false],
        ],
    ]);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks")
        ->assertOk()
        ->assertJsonPath('data.0.steps.0', ['name' => 'Login', 'status_code' => 200, 'response_time_ms' => 120, 'ok' => true])
        ->assertJsonPath('data.0.steps.1', ['name' => 'Get profile', 'status_code' => 401, 'response_time_ms' => 85, 'ok' => false]);
});

it('filters by status', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)->count(2)->create();
    MonitorCheck::factory()->forMonitor($this->monitor)->failed()->create();

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks?status=down")
        ->assertOk()
        ->assertJsonPath('meta.total', 1);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks?status=maybe")
        ->assertUnprocessable();
});

it('does not reveal checks of other organizations', function (): void {
    $foreign = Monitor::factory()->create();

    ($this->api)()->getJson("/api/v1/monitors/{$foreign->id}/checks")->assertNotFound();
});
