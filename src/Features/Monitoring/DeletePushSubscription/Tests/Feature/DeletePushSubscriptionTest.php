<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id);
});

it('cannot delete another users subscription', function (): void {
    $subscription = PushSubscription::factory()->forUser($this->owner, $this->organization)->create();

    ($this->api)(MonitoringFixtures::member($this->organization))
        ->deleteJson("/api/v1/push-subscriptions/{$subscription->id}")
        ->assertNotFound();

    expect($subscription->fresh())->not->toBeNull();
});
