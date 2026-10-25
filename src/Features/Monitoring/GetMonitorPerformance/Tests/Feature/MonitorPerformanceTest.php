<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Support\PerformanceStats;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo('2026-10-25 12:30:00');
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API']);
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
    $this->check = fn (string $at, int $ms, string $status = 'up', ?string $region = null) => MonitorCheck::factory()->forMonitor($this->monitor)
        ->create(['checked_at' => $at, 'response_time_ms' => $ms, 'status' => $status, 'region' => $region]);
});

it('computes percentiles', function (): void {
    expect(PerformanceStats::percentiles(range(1, 100)))->toBe(['checks' => 100, 'p50' => 50, 'p95' => 95, 'p99' => 99])
        ->and(PerformanceStats::percentiles([]))->toBe(['checks' => 0, 'p50' => null, 'p95' => null, 'p99' => null]);
});

it('returns hourly percentiles of successful checks', function (): void {
    foreach ([100, 200, 300, 400] as $ms) {
        ($this->check)('2026-10-25 12:10:00', $ms);
    }
    ($this->check)('2026-10-25 12:20:00', 9000, 'down');
    ($this->check)('2026-10-25 11:05:00', 80);

    $response = ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/performance")
        ->assertOk()
        ->assertJsonPath('data.period', '24h')
        ->assertJsonPath('data.bucket_hours', 1)
        ->assertJsonCount(24, 'data.buckets')
        ->assertJsonPath('data.summary.checks', 5);

    expect($response->json('data.buckets.23'))->toMatchArray(['checks' => 4, 'p50' => 200, 'p95' => 400, 'p99' => 400])
        ->and($response->json('data.buckets.22.p50'))->toBe(80);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/performance?period=30d")->assertOk()->assertJsonCount(30, 'data.buckets');
    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/performance?period=1y")->assertUnprocessable();
});

it('splits percentiles by region', function (): void {
    ($this->check)('2026-10-25 12:10:00', 50, 'up', 'eu');
    ($this->check)('2026-10-25 12:11:00', 250, 'up', 'us');

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/performance")
        ->assertJsonPath('data.regions', ['eu', 'us'])
        ->assertJsonPath('data.buckets.23.regions.eu.p50', 50)
        ->assertJsonPath('data.buckets.23.regions.us.p50', 250);
});

it('alerts monitors that are much slower than usual', function (): void {
    Notification::fake();
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();
    $this->monitor->update(['slowdown_alerts' => true]);

    foreach (range(1, 120) as $i) {
        ($this->check)(now()->subDays(2)->addMinutes($i)->toDateTimeString(), 150);
    }
    foreach (range(1, 12) as $i) {
        ($this->check)(now()->subMinutes($i * 4)->toDateTimeString(), 900);
    }

    $this->artisan('monitors:detect-slowdowns')->expectsOutput('Alerted 1 slow monitor(s).');
    $this->artisan('monitors:detect-slowdowns')->expectsOutput('Alerted 0 slow monitor(s).');

    $alert = Queue::pushed(DeliverAlertJob::class)->sole()->alert;
    expect($alert->kind->value)->toBe('monitor.slowdown')->and($alert->details)->toBe(['recent_ms' => 900, 'baseline_ms' => 150]);
});
