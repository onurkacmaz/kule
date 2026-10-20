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

it('pauses a monitor', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)()->postJson("/api/v1/monitors/{$monitor->id}/pause")
        ->assertOk()
        ->assertJsonPath('data.is_paused', true)
        ->assertJsonPath('message', 'Monitor paused successfully');

    expect($monitor->fresh()->is_paused)->toBeTrue();
});

it('cannot pause monitors of other organizations', function (): void {
    $foreign = Monitor::factory()->create();

    ($this->api)()->postJson("/api/v1/monitors/{$foreign->id}/pause")->assertNotFound();
});

it('requires the monitors.manage permission', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)(MonitoringFixtures::member($this->organization))
        ->postJson("/api/v1/monitors/{$monitor->id}/pause")
        ->assertForbidden();
});
