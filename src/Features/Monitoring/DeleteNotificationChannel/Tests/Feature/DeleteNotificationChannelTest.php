<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

it('deletes a channel and detaches it from its monitors', function (): void {
    $channel = NotificationChannel::factory()->forOrganization($this->organization)->create();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $monitor->notificationChannels()->attach($channel);

    ($this->api)()->deleteJson("/api/v1/notification-channels/{$channel->id}")->assertNoContent();

    expect(NotificationChannel::query()->withoutOrganization()->count())->toBe(0)
        ->and($monitor->notificationChannels()->count())->toBe(0);
});

it('cannot delete channels of other organizations', function (): void {
    $foreign = NotificationChannel::factory()->create();

    ($this->api)()->deleteJson("/api/v1/notification-channels/{$foreign->id}")->assertNotFound();

    expect($foreign->fresh())->not->toBeNull();
});

it('requires the alerting.manage permission', function (): void {
    $channel = NotificationChannel::factory()->forOrganization($this->organization)->create();

    ($this->api)(MonitoringFixtures::member($this->organization))
        ->deleteJson("/api/v1/notification-channels/{$channel->id}")
        ->assertForbidden();
});
