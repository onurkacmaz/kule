<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Events\IncidentAcknowledged;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->incident = Incident::factory()->forMonitor(Monitor::factory()->forOrganization($this->organization)->create())->create();
    $this->api = fn ($user) => $this->actingAs($user, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('lets the on-call role acknowledge an open incident', function (): void {
    Event::fake([IncidentAcknowledged::class]);
    $onCall = MonitoringFixtures::member($this->organization, 'on-call', [MonitoringPermissions::MANAGE_INCIDENTS]);

    ($this->api)($onCall)->postJson("/api/v1/incidents/{$this->incident->id}/acknowledge", ['note' => 'Looking into it'])
        ->assertOk()
        ->assertJsonPath('data.acknowledged_by', $onCall->id)
        ->assertJsonPath('data.acknowledgement_note', 'Looking into it');

    Event::assertDispatched(IncidentAcknowledged::class, fn ($event) => $event->incident->is($this->incident) && $event->user->is($onCall));
});

it('cannot acknowledge twice or acknowledge resolved incidents', function (): void {
    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$this->incident->id}/acknowledge")->assertOk();
    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$this->incident->id}/acknowledge")
        ->assertStatus(409)
        ->assertJsonPath('message', 'The incident has already been acknowledged.');

    $resolved = Incident::factory()->forMonitor($this->incident->monitor)->resolved()->create();

    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$resolved->id}/acknowledge")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Only open incidents can be acknowledged.');
});

it('requires the incidents.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->postJson("/api/v1/incidents/{$this->incident->id}/acknowledge")
        ->assertForbidden();

    // Managing monitors does not imply managing incidents.
    ($this->api)(MonitoringFixtures::member($this->organization, 'editor', [MonitoringPermissions::MANAGE_MONITORS]))
        ->postJson("/api/v1/incidents/{$this->incident->id}/acknowledge")
        ->assertForbidden();
});

it('cannot acknowledge incidents of other organizations', function (): void {
    ($this->api)($this->owner)->postJson('/api/v1/incidents/'.Incident::factory()->create()->id.'/acknowledge')->assertNotFound();
});
