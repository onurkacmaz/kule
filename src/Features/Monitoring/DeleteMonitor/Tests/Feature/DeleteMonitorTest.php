<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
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

it('ends the open incidents of the monitor it deletes, and only those', function (): void {
    $this->freezeTime();
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create();
    $other = Monitor::factory()->forOrganization($this->organization)->down()->create();
    $open = Incident::factory()->forMonitor($monitor)->create(['started_at' => now()->subHour()]);
    $resolvedAt = now()->subDay();
    $old = Incident::factory()->forMonitor($monitor)->resolved()->create(['started_at' => now()->subDays(2), 'resolved_at' => $resolvedAt]);
    $others = Incident::factory()->forMonitor($other)->create();

    ($this->api)()->deleteJson("/api/v1/monitors/{$monitor->id}")->assertNoContent();

    expect($open->fresh()->status->value)->toBe('resolved')
        ->and($open->fresh()->resolved_at->toDateTimeString())->toBe(now()->toDateTimeString())
        // An incident that was already over keeps the time it ended.
        ->and($old->fresh()->resolved_at->toDateTimeString())->toBe($resolvedAt->toDateTimeString())
        // Another monitor's incident is not touched.
        ->and($others->fresh()->status->value)->toBe('open')
        ->and($others->fresh()->resolved_at)->toBeNull();
});

it('does not send a recovery alert when the deleted monitor had an open incident', function (): void {
    Event::fake();
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create();
    Incident::factory()->forMonitor($monitor)->create();

    ($this->api)()->deleteJson("/api/v1/monitors/{$monitor->id}")->assertNoContent();

    Event::assertNotDispatched(MonitorRecovered::class);
});
