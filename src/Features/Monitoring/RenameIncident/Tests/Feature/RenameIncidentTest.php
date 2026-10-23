<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->incident = Incident::factory()->forMonitor(Monitor::factory()->forOrganization($this->organization)->create())->create();
    $this->api = fn ($user) => $this->actingAs($user, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('lets the on-call role rename an incident', function (): void {
    $onCall = MonitoringFixtures::member($this->organization, 'on-call', [MonitoringPermissions::MANAGE_INCIDENTS]);

    ($this->api)($onCall)->putJson("/api/v1/incidents/{$this->incident->id}", ['title' => 'Checkout is slow'])
        ->assertOk()
        ->assertJsonPath('data.title', 'Checkout is slow')
        ->assertJsonPath('data.updates', []);

    ($this->api)($onCall)->getJson("/api/v1/incidents/{$this->incident->id}")->assertJsonPath('data.title', 'Checkout is slow');
});

it('goes back to the monitor name with an empty title', function (?string $title): void {
    $this->incident->forceFill(['title' => 'Checkout is slow'])->save();

    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$this->incident->id}", ['title' => $title])
        ->assertOk()
        ->assertJsonPath('data.title', null);
})->with(['null' => [null], 'empty' => [''], 'blank' => ['   ']]);

it('validates the title', function (): void {
    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$this->incident->id}", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('title');

    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$this->incident->id}", ['title' => str_repeat('a', 256)])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('title');
});

it('requires the incidents.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->putJson("/api/v1/incidents/{$this->incident->id}", ['title' => 'Outage'])
        ->assertForbidden();

    expect($this->incident->fresh()->title)->toBeNull();
});

it('cannot rename incidents of other organizations', function (): void {
    $other = Incident::factory()->create();

    ($this->api)($this->owner)->putJson("/api/v1/incidents/{$other->id}", ['title' => 'Outage'])->assertNotFound();

    expect($other->fresh()->title)->toBeNull();
});
