<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs(MonitoringFixtures::member($this->organization), 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('lists incidents newest first with their monitor', function (): void {
    $website = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Website']);
    $api = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API']);
    Incident::factory()->forMonitor($website)->resolved()->create(['started_at' => now()->subDay()]);
    Incident::factory()->forMonitor($api)->create(['started_at' => now()->subHour()]);
    Incident::factory()->create();

    ($this->api)()->getJson('/api/v1/incidents')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.monitor.name', 'API')
        ->assertJsonPath('data.0.status', 'open')
        ->assertJsonPath('data.1.monitor.name', 'Website')
        ->assertJsonPath('data.1.status', 'resolved');
});

it('filters incidents', function (): void {
    $website = Monitor::factory()->forOrganization($this->organization)->create();
    $api = Monitor::factory()->forOrganization($this->organization)->create();
    Incident::factory()->forMonitor($website)->resolved()->create();
    Incident::factory()->forMonitor($api)->create();

    ($this->api)()->getJson('/api/v1/incidents?status=open')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.monitor_id', $api->id);
    ($this->api)()->getJson("/api/v1/incidents?monitor_id={$website->id}")->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', 'resolved');
    ($this->api)()->getJson('/api/v1/incidents?status=closed&monitor_id=1')->assertUnprocessable()->assertJsonValidationErrors(['status', 'monitor_id']);
});

it('keeps incidents of deleted monitors', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Retired']);
    Incident::factory()->forMonitor($monitor)->resolved()->create();
    $monitor->delete();

    ($this->api)()->getJson('/api/v1/incidents')->assertJsonPath('data.0.monitor.name', 'Retired');
});
