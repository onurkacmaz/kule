<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('soft deletes a monitor', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)()->deleteJson("/api/v1/monitors/{$monitor->id}")->assertNoContent();

    expect(Monitor::query()->withoutOrganization()->find($monitor->id))->toBeNull()
        ->and(Monitor::query()->withoutOrganization()->withTrashed()->find($monitor->id)->trashed())->toBeTrue();

    ($this->api)()->getJson("/api/v1/monitors/{$monitor->id}")->assertNotFound();
});

it('cannot delete monitors of other organizations', function (): void {
    $foreign = Monitor::factory()->create();

    ($this->api)()->deleteJson("/api/v1/monitors/{$foreign->id}")->assertNotFound();

    expect($foreign->fresh()->trashed())->toBeFalse();
});

it('records the deletion in the audit trail', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)()->deleteJson("/api/v1/monitors/{$monitor->id}")->assertNoContent();

    ($this->api)()->getJson('/api/v1/audit-logs')
        ->assertOk()
        ->assertJsonPath('data.0.metadata.route', 'api.v1.monitors.destroy');
});

it('requires the monitors.manage permission', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)(MonitoringFixtures::member($this->organization))
        ->deleteJson("/api/v1/monitors/{$monitor->id}")
        ->assertForbidden();
});
