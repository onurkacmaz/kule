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

it('posts updates that the incident lists newest first', function (): void {
    $onCall = MonitoringFixtures::member($this->organization, 'on-call', [MonitoringPermissions::MANAGE_INCIDENTS]);

    ($this->api)($onCall)->postJson("/api/v1/incidents/{$this->incident->id}/updates", [
        'status' => 'investigating',
        'message' => 'We are looking into failed payments.',
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'investigating')
        ->assertJsonPath('data.message', 'We are looking into failed payments.')
        ->assertJsonPath('data.created_by', $onCall->id)
        ->assertJsonPath('data.incident_id', $this->incident->id);

    $this->travel(5)->minutes();

    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$this->incident->id}/updates", [
        'status' => 'identified',
        'message' => 'A configuration change broke the payment provider.',
    ])->assertCreated();

    ($this->api)($onCall)->getJson("/api/v1/incidents/{$this->incident->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data.updates')
        ->assertJsonPath('data.updates.0.status', 'identified')
        ->assertJsonPath('data.updates.1.status', 'investigating');
});

it('posts updates on resolved incidents too', function (): void {
    $resolved = Incident::factory()->forMonitor($this->incident->monitor)->resolved()->create();

    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$resolved->id}/updates", [
        'status' => 'resolved',
        'message' => 'The provider fixed the issue on their side.',
    ])->assertCreated();

    // Posting "resolved" is a message; the monitor still decides when the incident ends.
    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$this->incident->id}/updates", [
        'status' => 'resolved',
        'message' => 'Fixed.',
    ])->assertCreated();

    expect($this->incident->fresh()->isOpen())->toBeTrue();
});

it('validates the status and the message', function (array $body, array $errors): void {
    ($this->api)($this->owner)->postJson("/api/v1/incidents/{$this->incident->id}/updates", $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errors);
})->with([
    'missing' => [[], ['status', 'message']],
    'unknown status' => [['status' => 'fixed', 'message' => 'Done'], ['status']],
    'empty message' => [['status' => 'monitoring', 'message' => ''], ['message']],
    'long message' => [['status' => 'monitoring', 'message' => str_repeat('a', 5001)], ['message']],
]);

it('requires the incidents.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->postJson("/api/v1/incidents/{$this->incident->id}/updates", ['status' => 'investigating', 'message' => 'On it'])
        ->assertForbidden();

    expect($this->incident->updates()->count())->toBe(0);
});

it('cannot post on incidents of other organizations', function (): void {
    ($this->api)($this->owner)
        ->postJson('/api/v1/incidents/'.Incident::factory()->create()->id.'/updates', ['status' => 'investigating', 'message' => 'On it'])
        ->assertNotFound();
});
