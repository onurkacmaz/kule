<?php

use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Events\SubscriptionUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);

    // Created one after the other, oldest first.
    $this->heartbeat = Monitor::factory()->forOrganization($this->organization)->heartbeat()->create(['created_at' => now()->subDays(5)]);
    $this->http = collect(range(4, 1))->map(fn (int $days) => Monitor::factory()->forOrganization($this->organization)
        ->create(['created_at' => now()->subDays($days), 'interval_seconds' => 30]));
    $this->pages = collect(range(3, 1))->map(fn (int $days) => StatusPage::factory()->forOrganization($this->organization)
        ->create(['created_at' => now()->subDays($days)]));

    $this->changePlan = function (string $slug): void {
        $subscription = Subscription::query()->where('organization_id', $this->organization->id)->sole();
        $subscription->forceFill(['plan_id' => Plan::query()->where('slug', $slug)->value('id')])->save();

        event(new SubscriptionUpdated($subscription->fresh('plan')));
    };
});

it('pauses what a downgrade no longer covers, without deleting anything', function (): void {
    ($this->changePlan)('free');

    expect($this->heartbeat->fresh()->is_paused)->toBeTrue()
        ->and($this->http->map(fn (Monitor $monitor) => $monitor->fresh()->is_paused)->all())->toBe([false, false, false, true])
        ->and(Monitor::query()->forOrganization($this->organization->id)->pluck('interval_seconds')->unique()->all())->toBe([300])
        ->and($this->pages->map(fn (StatusPage $page) => $page->fresh()->is_public)->all())->toBe([true, false, false])
        ->and(Monitor::query()->forOrganization($this->organization->id)->count())->toBe(5);

    expect(AuditLog::query()->where('event', 'monitor.paused_by_plan')->pluck('auditable_id')->sort()->values()->all())
        ->toBe(collect([$this->heartbeat->id, $this->http->last()->id])->sort()->values()->all());
});

it('pauses api flow monitors when the plan no longer includes them', function (): void {
    $flow = Monitor::factory()->forOrganization($this->organization)->create([
        'type' => 'api_flow',
        'steps' => [
            ['name' => 'Health', 'method' => 'GET', 'url' => 'https://api.example.com/health'],
        ],
    ]);

    ($this->changePlan)('free');

    expect($flow->fresh()->is_paused)->toBeTrue()
        ->and(AuditLog::query()->where('event', 'monitor.paused_by_plan')->where('auditable_id', $flow->id)->exists())->toBeTrue();
});

it('is idempotent', function (): void {
    ($this->changePlan)('free');
    ($this->changePlan)('free');

    expect(AuditLog::query()->where('event', 'monitor.paused_by_plan')->count())->toBe(2)
        ->and(Monitor::query()->forOrganization($this->organization->id)->where('is_paused', false)->count())->toBe(3);
});

it('keeps paused monitors and private pages until the plan allows them again', function (): void {
    ($this->changePlan)('free');

    ($this->api)()->postJson("/api/v1/monitors/{$this->http->last()->id}/resume")
        ->assertStatus(402)
        ->assertJsonPath('upgrade_required', true)
        ->assertJsonPath('message', 'Your plan allows 3 active monitors.');

    ($this->api)()->postJson("/api/v1/monitors/{$this->http->first()->id}/pause")->assertOk();

    // A slot is free again, but heartbeats stay a paid feature.
    ($this->api)()->postJson("/api/v1/monitors/{$this->heartbeat->id}/resume")
        ->assertStatus(402)
        ->assertJsonPath('message', 'Heartbeat monitors are not included in your plan.');
    ($this->api)()->postJson("/api/v1/monitors/{$this->http->last()->id}/resume")->assertOk();

    ($this->api)()->putJson("/api/v1/status-pages/{$this->pages->last()->id}", ['is_public' => true])
        ->assertStatus(402);
    ($this->api)()->putJson("/api/v1/status-pages/{$this->pages->first()->id}", ['title' => 'Still public'])
        ->assertOk();

    ($this->changePlan)('pro-monthly');

    // An upgrade does not resume anything on its own.
    expect($this->heartbeat->fresh()->is_paused)->toBeTrue();

    ($this->api)()->postJson("/api/v1/monitors/{$this->heartbeat->id}/resume")->assertOk();
    ($this->api)()->putJson("/api/v1/status-pages/{$this->pages->last()->id}", ['is_public' => true])->assertOk();
});

it('applies the module defaults once the subscription has ended', function (): void {
    $subscription = Subscription::query()->where('organization_id', $this->organization->id)->sole();
    $subscription->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()])->save();

    event(new SubscriptionUpdated($subscription->fresh('plan')));

    expect(Monitor::query()->forOrganization($this->organization->id)->where('is_paused', false)->count())->toBe(3)
        ->and(StatusPage::query()->forOrganization($this->organization->id)->where('is_public', true)->count())->toBe(1);
});
