<?php

namespace Features\Subscription\Shared\Support;

use App\Models\Organization;
use Features\Subscription\Shared\Contracts\BillingSubscription;
use Illuminate\Support\Facades\DB;

final class SubscriptionPaymentEvidence
{
    /**
     * Record a payment from a verified provider notification. The subscription
     * sync webhook can arrive later, so correlate by provider identifiers.
     */
    public function record(
        Organization $organization,
        string $provider,
        mixed $subscriptionId,
        mixed $paymentId,
        mixed $amount,
    ): void {
        if (! is_string($subscriptionId) || $subscriptionId === ''
            || ! is_string($paymentId) || $paymentId === ''
            || (! is_int($amount) && ! is_string($amount))) {
            return;
        }

        $amount = filter_var($amount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($amount === false) {
            return;
        }

        DB::table('subscription_payment_evidence')->insertOrIgnore([
            'organization_id' => $organization->getKey(),
            'provider' => $provider,
            'provider_subscription_id' => $subscriptionId,
            'provider_payment_id' => $paymentId,
            'amount' => $amount,
            'recorded_at' => now(),
        ]);
    }

    public function existsFor(Organization $organization, BillingSubscription $subscription): bool
    {
        return DB::table('subscription_payment_evidence')
            ->where('organization_id', $organization->getKey())
            ->where('provider', $subscription->provider())
            ->where('provider_subscription_id', $subscription->providerId())
            ->exists();
    }
}
