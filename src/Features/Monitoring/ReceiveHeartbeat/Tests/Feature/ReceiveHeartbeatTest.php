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

it('times job runs between their start and end pings', function (): void {
    $token = $this->monitor->heartbeat_token;

    $this->postJson("/api/v1/heartbeats/{$token}/start")->assertAccepted();
    expect($this->monitor->fresh()->runIsInProgress())->toBeTrue()
        ->and($this->monitor->checks()->count())->toBe(0);

    $this->travel(42)->seconds();
    $this->postJson("/api/v1/heartbeats/{$token}?exit_code=0")->assertAccepted();

    $monitor = $this->monitor->fresh();
    expect($monitor->status)->toBe(MonitorStatus::UP)
        ->and($monitor->last_run_duration_ms)->toBe(42000)
        ->and($monitor->last_run_exit_code)->toBe(0)
        ->and($monitor->checks()->sole()->response_time_ms)->toBe(42000);

    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->getJson("/api/v1/monitors/{$monitor->id}")
        ->assertJsonPath('data.heartbeat.last_run.duration_ms', 42000)
        ->assertJsonPath('data.heartbeat.last_run.running', false);
});

it('marks the monitor down when a job fails', function (string $url, string $cause): void {
    $this->monitor->forceFill(['status' => MonitorStatus::UP, 'failure_threshold' => 1])->save();

    $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}{$url}")->assertAccepted();

    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::DOWN)
        ->and(Incident::query()->withoutOrganization()->where('monitor_id', $this->monitor->id)->sole()->cause)->toBe($cause);
})->with([
    'exit code' => ['?exit_code=2', 'The job failed with exit code 2.'],
    '/fail' => ['/fail', 'The job reported a failure.'],
]);

it('marks the monitor down when a run takes too long', function (): void {
    $this->monitor->forceFill(['status' => MonitorStatus::UP, 'failure_threshold' => 1, 'last_heartbeat_at' => now(), 'next_check_at' => now()->addHour()])->save();
    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->putJson("/api/v1/monitors/{$this->monitor->id}", ['heartbeat_max_duration_seconds' => 600])
        ->assertOk()->assertJsonPath('data.heartbeat.max_duration_seconds', 600);

    $this->travel(1)->minute();
    $this->postJson("/api/v1/heartbeats/{$this->monitor->heartbeat_token}/start")->assertAccepted();
    expect($this->monitor->fresh()->next_check_at->timestamp)->toBe(now()->addSeconds(600)->timestamp);

    $this->travel(11)->minutes();
    $this->artisan('monitors:dispatch');

    $incident = Incident::query()->withoutOrganization()->where('monitor_id', $this->monitor->id)->sole();
    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::DOWN)
        ->and($incident->cause)->toStartWith('The job started at ')
        ->and($incident->cause)->toEndWith('has not finished within 600 seconds.');
});
