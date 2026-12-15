<?php

namespace Features\Subscription\Shared\Support;

use App\Models\Organization;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Contracts\BillingSubscription;

final readonly class McpEligibility
{
    public function __construct(private SubscriptionPaymentEvidence $payments) {}

    public function allows(Organization $organization): bool
    {
        $subscription = $this->qualifyingSubscription($organization);

        return $subscription !== null && $this->payments->existsFor($organization, $subscription);
    }

    public function qualifyingSubscription(Organization $organization): ?BillingSubscription
    {
        $subscription = $organization->activeSubscription();

        if ($subscription === null || $subscription->isLocal() || ! $subscription->valid()
            || $subscription->providerStatus() === 'trialing' || $subscription->isTrialing()) {
            return null;
        }

        /** @var Plan|null $plan */
        $plan = $subscription->plan()->first();

        return $plan?->hasFeature('mcp-access') ? $subscription : null;
    }
}
