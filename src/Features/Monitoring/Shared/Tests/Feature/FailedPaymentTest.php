<?php

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Infrastructure\Paddle\PaddleBillable;
use Features\Subscription\Shared\Events\SubscriptionUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * A check of the monitor, the given number of days ago.
 */
function checkDaysAgo(Monitor $monitor, int $days): void
{
    MonitorCheck::factory()->forMonitor($monitor)->create(['checked_at' => now()->subDays($days)]);
}

function remainingCheckAges(Organization $organization): array
{
    return MonitorCheck::query()->forOrganization($organization->id)->orderByDesc('checked_at')->get()
        ->map(fn (MonitorCheck $check) => (int) round($check->checked_at->diffInDays(now())))
        ->all();
}

describe('with Stripe', function (): void {
    beforeEach(function (): void {
        config(['billing.past_due_grace_days' => 7]);

        [, $this->organization] = MonitoringFixtures::organization('pro-monthly');
        $this->subscription = Subscription::query()->where('organization_id', $this->organization->id)->sole();
        $this->monitors = collect(range(5, 1))->map(fn (int $days) => Monitor::factory()->forOrganization($this->organization)
            ->create(['created_at' => now()->subDays($days)]));

        $this->setStatus = function (string $status): void {
            $this->subscription->forceFill(['stripe_status' => $status])->save();

            event(new SubscriptionUpdated($this->subscription->fresh('plan')));
        };
    });

    it('keeps the Pro limits while the payment is retried', function (): void {
        ($this->setStatus)('past_due');

        expect($this->monitors->filter(fn (Monitor $monitor) => $monitor->fresh()->is_paused))->toBeEmpty()
            ->and((new MonitoringLimits($this->organization))->checkRetentionDays())->toBe(90);
    });

    it('applies the free limits once the payment grace period is over', function (): void {
        ($this->setStatus)('past_due');
        $this->travel(8)->days();

        $this->artisan('subscriptions:end-payment-grace')->assertSuccessful();

        expect($this->monitors->map(fn (Monitor $monitor) => $monitor->fresh()->is_paused)->all())->toBe([false, false, false, true, true]);
    });

    it('keeps the check history of the paid plan while the subscription is past due', function (): void {
        $monitor = $this->monitors->first();
        foreach ([1, 20, 60, 100] as $days) {
            checkDaysAgo($monitor, $days);
        }

        ($this->setStatus)('past_due');
        // Well past the grace period: the free limits apply, the payment can still go through.
        $this->travel(20)->days();

        expect((new MonitoringLimits($this->organization))->checkRetentionDays())->toBe(7);

        $this->artisan('monitors:prune-checks')->assertSuccessful();

        expect(remainingCheckAges($this->organization))->toBe([21, 40, 80]);
    });

    it('deletes the history down to the free retention once the subscription has ended', function (): void {
        $monitor = $this->monitors->first();
        foreach ([1, 20, 60] as $days) {
            checkDaysAgo($monitor, $days);
        }

        ($this->setStatus)('past_due');
        $this->subscription->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()])->save();

        $this->artisan('monitors:prune-checks')->assertSuccessful();

        expect(remainingCheckAges($this->organization))->toBe([1]);
    });

    it('keeps everything when the paid plan keeps history forever', function (): void {
        $this->subscription->plan->update(['limits' => [...$this->subscription->plan->limits, 'check_retention_days' => -1]]);
        checkDaysAgo($this->monitors->first(), 400);

        ($this->setStatus)('past_due');
        $this->travel(20)->days();

        expect((new MonitoringLimits($this->organization))->checkRetentionDaysToKeep())->toBe(-1);
    });
});

describe('with Paddle', function (): void {
    beforeEach(function (): void {
        config([
            'billing.provider' => 'paddle',
            'billing.past_due_grace_days' => 7,
            'cashier.api_key' => 'pdl_test_key',
            'cashier.sandbox' => true,
        ]);

        MonitoringFixtures::seedCatalogue();
        $this->organization = Organization::factory()->create();
        $this->monitor = Monitor::factory()->forOrganization($this->organization)->create();

        $this->subscription = PaddleBillable::of($this->organization)->subscriptions()->create([
            'type' => 'default',
            'paddle_id' => 'sub_failed_payment',
            'status' => 'active',
            'plan_id' => Plan::query()->where('slug', 'pro-monthly')->value('id'),
        ]);
    });

    it('keeps the Pro retention during the payment grace period', function (): void {
        $this->subscription->forceFill(['status' => 'past_due'])->save();

        expect((new MonitoringLimits($this->organization))->checkRetentionDays())->toBe(90);
    });

    it('keeps the check history of the paid plan while the subscription is past due', function (): void {
        foreach ([1, 20, 60, 100] as $days) {
            checkDaysAgo($this->monitor, $days);
        }

        $this->subscription->forceFill(['status' => 'past_due'])->save();
        $this->travel(20)->days();

        $this->artisan('monitors:prune-checks')->assertSuccessful();

        expect(remainingCheckAges($this->organization))->toBe([21, 40, 80]);
    });

    it('deletes the history down to the free retention once the subscription is canceled', function (): void {
        foreach ([1, 20] as $days) {
            checkDaysAgo($this->monitor, $days);
        }

        $this->subscription->forceFill(['status' => 'canceled', 'ends_at' => now()])->save();

        $this->artisan('monitors:prune-checks')->assertSuccessful();

        expect(remainingCheckAges($this->organization))->toBe([1]);
    });
});
