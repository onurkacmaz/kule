<?php

namespace Features\Subscription\Shared\Commands;

use App\Models\Organization;
use Features\Subscription\Shared\Support\McpEligibility;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Features\Subscription\Shared\Support\SubscriptionPaymentHistory;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class ReconcileMcpPayments extends Command
{
    protected $signature = 'subscriptions:reconcile-mcp-payments
        {--organization= : Limit the reconciliation to an organization UUID}
        {--dry-run : Check provider history without recording payment evidence}';

    protected $description = 'Verify earlier payments for subscriptions that qualify for MCP';

    public function handle(
        McpEligibility $eligibility,
        SubscriptionPaymentEvidence $evidence,
        SubscriptionPaymentHistory $history,
    ): int {
        $organizationId = $this->option('organization');

        if ($organizationId !== null && ! Str::isUuid($organizationId)) {
            $this->error('The organization option must be a UUID.');

            return self::INVALID;
        }

        $query = Organization::query()->when($organizationId !== null, fn ($query) => $query->whereKey($organizationId));
        $verified = $alreadyRecorded = $unverified = $failed = 0;

        foreach ($query->lazyById() as $organization) {
            $subscription = $eligibility->qualifyingSubscription($organization);

            if ($subscription === null || $subscription->isLocal()) {
                continue;
            }

            if ($evidence->existsFor($organization, $subscription)) {
                $alreadyRecorded++;

                continue;
            }

            try {
                $payment = $history->findPayment($organization, $subscription);

                if ($payment === null) {
                    $unverified++;

                    continue;
                }

                if (! $this->option('dry-run')) {
                    $evidence->record($organization, $subscription->provider(), $payment->subscriptionId, $payment->paymentId, $payment->amount);

                    if (! $evidence->existsFor($organization, $subscription)) {
                        $unverified++;

                        continue;
                    }
                }

                $verified++;
            } catch (Throwable) {
                $failed++;
                $this->error("Could not verify payment for organization {$organization->id}.");
            }
        }

        if ($this->option('dry-run')) {
            $this->info('Dry run. Payment evidence was not written.');
        }

        $this->info("Verified: {$verified}. Already recorded: {$alreadyRecorded}. No verified payment: {$unverified}. Failed lookups: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
