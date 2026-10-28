<?php

namespace Features\Subscription\Subscribe\Application;

use App\Models\Organization;
use DomainException;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Events\SubscriptionCreated;
use Illuminate\Support\Facades\DB;

class GrantPlan
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Put an organization on a plan without a payment provider: nothing is
     * charged and the plan runs until it is changed. Paid plans are granted
     * this way by hand while paid plans are turned off, e.g. when a team asks
     * for one by e-mail.
     *
     * @throws DomainException when a payment provider bills the organization, or it is already on the plan
     */
    public function __invoke(Organization $organization, Plan $plan): Subscription
    {
        $current = $organization->activeSubscription();

        if ($current && ! $current->isLocal()) {
            $provider = ucfirst($current->provider());

            throw new DomainException("The organization pays for its plan through {$provider}. Change it from the app or the {$provider} dashboard instead.");
        }

        if ($current?->plan_id === $plan->id) {
            throw new DomainException("The organization is already on {$plan->slug}.");
        }

        /** @var Subscription $subscription */
        $subscription = DB::transaction(function () use ($organization, $plan, $current): Subscription {
            $current?->cancelNow();

            return $organization->subscriptions()->create([
                'type' => 'default',
                'name' => 'default',
                'plan_id' => $plan->id,
                'stripe_id' => Subscription::makeLocalStripeId(),
                'stripe_status' => 'active',
                'stripe_price' => null,
                'quantity' => 1,
                'starts_at' => now(),
            ]);
        });

        // Brings monitors, status pages and channels in line with the plan.
        event(new SubscriptionCreated($subscription->fresh(['plan'])));

        rescue(fn () => $this->auditLogger->action('subscription.granted', $subscription, [
            'plan' => $plan->slug,
            'previous_plan' => $current?->plan?->slug,
        ], $organization->id));

        return $subscription;
    }
}
