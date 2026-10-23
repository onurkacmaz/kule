<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->incident = Incident::factory()->forMonitor(Monitor::factory()->forOrganization($this->organization)->create())->create();
    $this->update = IncidentUpdate::factory()->forIncident($this->incident)->create();
    $this->api = fn ($user) => $this->actingAs($user, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('deletes an update', function (): void {
    ($this->api)($this->owner)->deleteJson("/api/v1/incidents/{$this->incident->id}/updates/{$this->update->id}")->assertNoContent();

    expect(IncidentUpdate::query()->withoutOrganization()->find($this->update->id))->toBeNull();
    ($this->api)($this->owner)->getJson("/api/v1/incidents/{$this->incident->id}")->assertJsonPath('data.updates', []);
});

it('requires the incidents.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->deleteJson("/api/v1/incidents/{$this->incident->id}/updates/{$this->update->id}")
        ->assertForbidden();

    expect($this->update->fresh())->not->toBeNull();
});

it('only deletes updates of the incident, in the organization', function (): void {
    $sibling = Incident::factory()->forMonitor($this->incident->monitor)->create();
    $foreign = IncidentUpdate::factory()->create();

    ($this->api)($this->owner)->deleteJson("/api/v1/incidents/{$sibling->id}/updates/{$this->update->id}")->assertNotFound();
    ($this->api)($this->owner)->deleteJson("/api/v1/incidents/{$foreign->incident_id}/updates/{$foreign->id}")->assertNotFound();

    expect($this->update->fresh())->not->toBeNull()
        ->and($foreign->fresh())->not->toBeNull();
});

it('goes away with its incident', function (): void {
    $this->incident->delete();

    expect(IncidentUpdate::query()->withoutOrganization()->find($this->update->id))->toBeNull();
});
