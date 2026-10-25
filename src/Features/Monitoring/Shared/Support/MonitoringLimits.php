<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Subscription\Shared\Support\ResourceLimits;
use Features\Subscription\Shared\Support\UsageTracker;

/**
 * Plan limits and features of the monitoring product, read through the
 * boilerplate's ResourceLimits (with the defaults the module registers).
 */
final class MonitoringLimits
{
    public const string FEATURE_HEARTBEAT_MONITORS = 'heartbeat-monitors';

    public const string FEATURE_STATUS_PAGE_BRANDING = 'status-page-branding';

    public const string FEATURE_STATUS_PAGE_CUSTOM_DOMAIN = 'status-page-custom-domain';

    public const string FEATURE_ADVANCED_ALERT_CHANNELS = 'advanced-alert-channels';

    public const string FEATURE_STATUS_PAGE_SUBSCRIBERS = 'status-page-subscribers';

    public const string FEATURE_STATUS_PAGE_PRIVATE = 'status-page-private';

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

    public function hasFeature(string $feature): bool
    {
        return $this->limits->hasFeature($feature);
    }
}
