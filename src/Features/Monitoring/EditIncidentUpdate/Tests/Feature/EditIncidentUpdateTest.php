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
    $this->update = IncidentUpdate::factory()->forIncident($this->incident)->create(['created_by' => $this->owner->id]);
    $this->api = fn ($user) => $this->actingAs($user, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('edits the message or the status of an update', function (): void {
    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$this->incident->id}/updates/{$this->update->id}", ['message' => 'We found the cause.'])
        ->assertOk()
        ->assertJsonPath('data.message', 'We found the cause.')
        ->assertJsonPath('data.status', 'investigating');

    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$this->incident->id}/updates/{$this->update->id}", ['status' => 'identified'])
        ->assertOk()
        ->assertJsonPath('data.message', 'We found the cause.')
        ->assertJsonPath('data.status', 'identified');
});

it('validates the changes', function (): void {
    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$this->incident->id}/updates/{$this->update->id}", ['status' => 'done', 'message' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status', 'message']);
});

it('requires the incidents.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->putJson("/api/v1/incidents/{$this->incident->id}/updates/{$this->update->id}", ['message' => 'Changed'])
        ->assertForbidden();
});

it('only edits updates of the incident, in the organization', function (): void {
    $sibling = Incident::factory()->forMonitor($this->incident->monitor)->create();
    $foreign = IncidentUpdate::factory()->create();

    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$sibling->id}/updates/{$this->update->id}", ['message' => 'Changed'])->assertNotFound();
    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$foreign->incident_id}/updates/{$foreign->id}", ['message' => 'Changed'])->assertNotFound();

    expect($this->update->fresh()->message)->toBe('We are looking into it.')
        ->and($foreign->fresh()->message)->toBe('We are looking into it.');
});
