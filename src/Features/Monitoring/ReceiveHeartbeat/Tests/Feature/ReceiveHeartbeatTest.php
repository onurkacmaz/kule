<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->heartbeat()->create(['interval_seconds' => 3600]);
});

it('records a heartbeat without authentication', function (string $method): void {
    $this->json($method, "/api/v1/heartbeats/{$this->monitor->heartbeat_token}")
        ->assertAccepted();

    $monitor = $this->monitor->fresh();

    expect($monitor->status)->toBe(MonitorStatus::UP)
        ->and($monitor->last_heartbeat_at->timestamp)->toBe(now()->timestamp)
        ->and($monitor->next_check_at->timestamp)->toBe(now()->addSeconds(3660)->timestamp)
        ->and($monitor->checks()->count())->toBe(1);
})->with(['GET', 'POST', 'HEAD']);

it('resolves the incident of a down heartbeat monitor', function (): void {
    $this->monitor->forceFill(['status' => MonitorStatus::DOWN])->save();
    $incident = Incident::factory()->forMonitor($this->monitor)->create();

    $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")
        ->assertAccepted()
        ->assertJsonPath('message', 'Heartbeat received');

    expect($incident->fresh()->isOpen())->toBeFalse();
});

it('ignores heartbeats of paused monitors', function (): void {
    $this->monitor->forceFill(['is_paused' => true])->save();

    $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")
        ->assertAccepted()
        ->assertJsonPath('message', 'Monitor is paused; heartbeat ignored');

    expect($this->monitor->fresh()->last_heartbeat_at)->toBeNull();
});

it('rejects unknown tokens and http monitors', function (): void {
    $this->postJson('/api/v1/heartbeats/unknowntoken')->assertNotFound();

    $http = Monitor::factory()->forOrganization($this->organization)->create(['heartbeat_token' => 'httpmonitortoken']);
    $this->postJson('/api/v1/heartbeats/httpmonitortoken')->assertNotFound();

    expect($http->fresh()->last_heartbeat_at)->toBeNull();
});

it('rejects heartbeats of inactive organizations', function (): void {
    $this->organization->forceFill(['is_active' => false])->save();

    $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")->assertNotFound();
});

it('only accepts heartbeats from allowed addresses', function (): void {
    $this->monitor->forceFill(['allowed_ips' => ['203.0.113.0/24']])->save();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")
        ->assertForbidden()
        ->assertJsonPath('status', 'error');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")
        ->assertAccepted();
});

it('throttles heartbeats per token', function (): void {
    foreach (range(1, 30) as $ignored) {
        $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")->assertAccepted();
    }

    $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}")->assertTooManyRequests();
});
