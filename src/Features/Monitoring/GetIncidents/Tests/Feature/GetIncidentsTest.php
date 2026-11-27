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

it('hides incidents of deleted monitors unless asked for them', function (): void {
    $retired = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Retired']);
    $live = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Live']);
    Incident::factory()->forMonitor($retired)->resolved()->create(['started_at' => now()->subDay()]);
    Incident::factory()->forMonitor($retired)->create(['started_at' => now()->subHours(2)]);
    Incident::factory()->forMonitor($live)->create(['started_at' => now()->subHour()]);
    $retired->delete();

    ($this->api)()->getJson('/api/v1/incidents')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.monitor.name', 'Live');

    // The history stays: it is only a matter of showing it.
    ($this->api)()->getJson('/api/v1/incidents?include_deleted=1')
        ->assertOk()
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('data.2.monitor.name', 'Retired');

    ($this->api)()->getJson('/api/v1/incidents?include_deleted=0')->assertJsonPath('meta.total', 1);
});

it('keeps the status filter when deleted monitors are included or not', function (): void {
    $retired = Monitor::factory()->forOrganization($this->organization)->create();
    Incident::factory()->forMonitor($retired)->create();
    $retired->delete();

    ($this->api)()->getJson('/api/v1/incidents?status=open')->assertJsonPath('meta.total', 0);
    ($this->api)()->getJson('/api/v1/incidents?status=open&include_deleted=true')->assertJsonPath('meta.total', 1);
});

it('still opens an incident of a deleted monitor by its address', function (): void {
    $retired = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Retired']);
    $incident = Incident::factory()->forMonitor($retired)->resolved()->create();
    $retired->delete();

    ($this->api)()->getJson("/api/v1/incidents/{$incident->id}")->assertOk()->assertJsonPath('data.monitor.name', 'Retired');
});

it('rejects a malformed include_deleted', function (): void {
    ($this->api)()->getJson('/api/v1/incidents?include_deleted=maybe')->assertUnprocessable()->assertJsonValidationErrors(['include_deleted']);
});
