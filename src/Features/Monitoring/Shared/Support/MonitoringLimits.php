<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Subscription\Shared\Contracts\BillingGateway;
use Features\Subscription\Shared\Contracts\BillingSubscription;
use Features\Subscription\Shared\Enums\SubscriptionStatus;
use Features\Subscription\Shared\Support\ResourceLimits;
use Features\Subscription\Shared\Support\UsageTracker;

/**
 * Plan limits and features of the monitoring product, read through the
 * boilerplate's ResourceLimits (with the defaults the module registers).
 */
final class MonitoringLimits
{
    public const string FEATURE_HEARTBEAT_MONITORS = 'heartbeat-monitors';

    public const string FEATURE_MULTI_STEP_CHECKS = 'multi-step-checks';

    public const string FEATURE_BROWSER_CHECKS = 'browser-checks';

    public const string FEATURE_STATUS_PAGE_BRANDING = 'status-page-branding';

    public const string FEATURE_STATUS_PAGE_CUSTOM_DOMAIN = 'status-page-custom-domain';

    public const string FEATURE_ADVANCED_ALERT_CHANNELS = 'advanced-alert-channels';

    public const string FEATURE_STATUS_PAGE_SUBSCRIBERS = 'status-page-subscribers';

    public const string FEATURE_STATUS_PAGE_PRIVATE = 'status-page-private';

    public const string FEATURE_AI_INCIDENT_SUMMARY = 'ai-incident-summary';

    private readonly ResourceLimits $limits;

    public function __construct(private readonly Organization $organization)
    {
        $this->limits = new ResourceLimits($organization);
    }

    /**
     * The plan's limit for the resource; negative means unlimited.
     */
    public function limit(string $resource): int
    {
        $limit = $this->limits->getLimit($resource);

        return is_numeric($limit) ? (int) $limit : -1;
    }

    public function current(string $resource): int
    {
        return (new UsageTracker($this->organization))->getCurrentCount($resource);
    }

    public function hasReached(string $resource): bool
    {
        $limit = $this->limit($resource);

        return $limit >= 0 && $this->current($resource) >= $limit;
    }

    /**
     * @return array{current: int, limit: int, remaining: int}
     */
    public function summary(string $resource): array
    {
        $limit = $this->limit($resource);
        $current = $this->current($resource);

        return [
            'current' => $current,
            'limit' => $limit,
            'remaining' => $limit < 0 ? -1 : max(0, $limit - $current),
        ];
    }

    public function minIntervalSeconds(): int
    {
        return max(1, $this->limit('min_interval_seconds'));
    }

    public function checkRetentionDays(): int
    {
        return $this->limit('check_retention_days');
    }

    /**
     * How long check history is kept before it is deleted: the plan's
     * retention, or the longer retention of the plan the organization pays
     * for while that subscription is past due. Past the payment grace period
     * the free limits apply, yet the payment can still go through: the
     * history is only deleted down to the lower retention once the
     * subscription has ended. Negative means unlimited.
     */
    public function checkRetentionDaysToKeep(): int
    {
        $days = $this->checkRetentionDays();

        foreach ($this->pastDueSubscriptions() as $subscription) {
            $paid = $subscription->plan?->getLimit('check_retention_days');

            if (! is_numeric($paid)) {
                continue;
            }

            $paid = (int) $paid;

            if ($paid < 0 || $days < 0) {
                return -1;
            }

            $days = max($days, $paid);
        }

        return $days;
    }

    public function hasFeature(string $feature): bool
    {
        return $this->limits->hasFeature($feature);
    }

    /**
     * @return iterable<BillingSubscription>
     */
    private function pastDueSubscriptions(): iterable
    {
        return app(BillingGateway::class)->subscriptions($this->organization)
            ->filter(fn (BillingSubscription $subscription) => $subscription->subscriptionStatus() === SubscriptionStatus::PAST_DUE);
    }
}
