<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('returns the monitor with its availability', function (): void {
    MonitorCheck::factory()->forMonitor($this->monitor)->count(3)->create(['response_time_ms' => 100, 'checked_at' => now()->subHour()]);
    MonitorCheck::factory()->forMonitor($this->monitor)->failed()->create(['checked_at' => now()->subHours(2)]);
    MonitorCheck::factory()->forMonitor($this->monitor)->failed()->create(['checked_at' => now()->subDays(3)]);
    MonitorCheck::factory()->forMonitor($this->monitor)->create(['response_time_ms' => 400, 'checked_at' => now()->subDays(20)]);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $this->monitor->id)
        ->assertJsonPath('data.status', 'up')
        ->assertJsonPath('data.stats.last_24h', ['checks' => 4, 'failed' => 1, 'uptime_percentage' => 75, 'avg_response_time_ms' => 100])
        ->assertJsonPath('data.stats.last_7d.checks', 5)
        ->assertJsonPath('data.stats.last_7d.uptime_percentage', 60)
        ->assertJsonPath('data.stats.last_30d.checks', 6)
        ->assertJsonPath('data.stats.last_30d.avg_response_time_ms', 175)
        ->assertJsonMissingPath('data.stats.response_time_percentiles_7d');
});

it('reports no uptime without checks', function (): void {
    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}")
        ->assertOk()
        ->assertJsonPath('data.stats.last_24h', ['checks' => 0, 'failed' => 0, 'uptime_percentage' => null, 'avg_response_time_ms' => null]);
});

it('adds response time percentiles when advanced analytics are enabled', function (): void {
    OrganizationSetting::factory()->create([
        'organization_id' => $this->organization->id,
        'feature_flags' => ['advanced_analytics' => true],
    ]);

    foreach (range(1, 20) as $milliseconds) {
        MonitorCheck::factory()->forMonitor($this->monitor)->create(['response_time_ms' => $milliseconds * 10, 'checked_at' => now()->subMinutes($milliseconds)]);
    }

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}")
        ->assertOk()
        ->assertJsonPath('data.stats.response_time_percentiles_7d', ['p50' => 100, 'p95' => 190, 'p99' => 200]);
});

it('returns empty percentiles without checks', function (): void {
    OrganizationSetting::factory()->create([
        'organization_id' => $this->organization->id,
        'feature_flags' => ['advanced_analytics' => true],
    ]);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}")
        ->assertJsonPath('data.stats.response_time_percentiles_7d', ['p50' => null, 'p95' => null, 'p99' => null]);
});

it('does not reveal monitors of other organizations', function (): void {
    $foreign = Monitor::factory()->create();

    ($this->api)()->getJson("/api/v1/monitors/{$foreign->id}")
        ->assertNotFound()
        ->assertJsonPath('message', 'Resource not found.');

    ($this->api)()->getJson('/api/v1/monitors/not-a-uuid')->assertNotFound();
});
