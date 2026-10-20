<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('returns an incident with its duration', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $incident = Incident::factory()->forMonitor($monitor)->create([
        'cause' => 'Unexpected HTTP status 502.',
        'started_at' => now()->subMinutes(30),
        'resolved_at' => now()->subMinutes(10),
        'status' => 'resolved',
    ]);

    ($this->api)()->getJson("/api/v1/incidents/{$incident->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $incident->id)
        ->assertJsonPath('data.monitor.id', $monitor->id)
        ->assertJsonPath('data.cause', 'Unexpected HTTP status 502.')
        ->assertJsonPath('data.duration_seconds', 1200);
});

it('does not reveal incidents of other organizations', function (): void {
    ($this->api)()->getJson('/api/v1/incidents/'.Incident::factory()->create()->id)->assertNotFound();
});
