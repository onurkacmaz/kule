<?php

use App\Models\Organization;
use Features\Audit\Infrastructure\Eloquent\Models\AuditLog;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Infrastructure\Paddle\PaddleBillable;
use Features\Subscription\Shared\Notifications\SubscriptionCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    config(['billing.paid_plans_enabled' => false]);

    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    // On the free plan without Stripe, as every new organization starts.
    Subscription::query()->where('organization_id', $this->organization->id)->update(['stripe_id' => Subscription::makeLocalStripeId()]);
});

it('puts an organization on a paid plan without Stripe while paid plans are turned off', function (): void {
    $free = $this->organization->activeSubscription();

    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'pro-monthly'])
        ->expectsOutput("{$this->organization->name} ({$this->organization->id}) is now on Pro.")
        ->assertSuccessful();

    $subscription = $this->organization->activeSubscription();

    expect($subscription->plan->slug)->toBe('pro-monthly')
        ->and($subscription->isLocal())->toBeTrue()
        ->and($subscription->trial_ends_at)->toBeNull()
        ->and($free->fresh()->stripe_status)->toBe('canceled')
        ->and(AuditLog::query()->where('event', 'subscription.granted')->sole()->metadata)
        ->toMatchArray(['plan' => 'pro-monthly', 'previous_plan' => 'free']);

    Notification::assertSentTimes(SubscriptionCreatedNotification::class, 1);

    $this->actingAs($this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->getJson('/api/v1/subscriptions')
        ->assertOk()
        ->assertJsonPath('data.plan.slug', 'pro-monthly')
        ->assertJsonPath('data.is_local', true);
});

it('applies the new plan to monitors at once', function (): void {
    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'pro-monthly'])->assertSuccessful();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['interval_seconds' => 30]);

    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'free'])->assertSuccessful();

    expect($this->organization->activeSubscription()->plan->slug)->toBe('free')
        ->and($monitor->fresh()->interval_seconds)->toBe(300);
});

it('leaves organizations billed through Stripe alone', function (): void {
    Subscription::query()->where('organization_id', $this->organization->id)->update(['stripe_id' => 'sub_123']);

    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'pro-monthly'])
        ->expectsOutput('The organization pays for its plan through Stripe. Change it from the app or the Stripe dashboard instead.')
        ->assertFailed();

    expect($this->organization->activeSubscription()->plan->slug)->toBe('free');
});

it('leaves organizations billed through Paddle alone', function (): void {
    config(['billing.provider' => 'paddle']);
    PaddleBillable::of($this->organization)->subscriptions()->create([
        'type' => 'default',
        'paddle_id' => 'sub_1',
        'status' => 'active',
        'plan_id' => Plan::query()->where('slug', 'pro-monthly')->value('id'),
    ]);

    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'pro-yearly'])
        ->expectsOutput('The organization pays for its plan through Paddle. Change it from the app or the Paddle dashboard instead.')
        ->assertFailed();

    expect($this->organization->activeSubscription()->provider())->toBe('paddle');
});

it('refuses the plan the organization is already on', function (): void {
    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'free'])
        ->expectsOutput('The organization is already on free.')
        ->assertFailed();

    expect($this->organization->subscriptions()->count())->toBe(1);
});

it('names the active plans when the plan does not exist', function (): void {
    Plan::query()->where('slug', 'pro-yearly')->update(['is_active' => false]);

    $this->artisan('subscriptions:grant-plan', ['organization' => $this->organization->id, 'plan' => 'enterprise'])
        ->expectsOutput('No active plan has the slug enterprise. Active plans: free, pro-monthly.')
        ->assertFailed();
});

it('fails for an unknown organization', function (): void {
    $id = (string) Str::uuid();

    $this->artisan('subscriptions:grant-plan', ['organization' => $id, 'plan' => 'pro-monthly'])
        ->expectsOutput("No organization has the id {$id}.")
        ->assertFailed();

    expect(Organization::query()->count())->toBe(1);
});
