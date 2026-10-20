<?php

namespace Features\Monitoring\GetMonitoringUsage\Application;

use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\ResourceCounters;
use Features\Subscription\Shared\Support\UsageTracker;

class GetMonitoringUsageHandler
{
    public function __invoke(GetMonitoringUsage $command): array
    {
        $limits = new MonitoringLimits($command->organization);

        $resources = [];

        foreach (['monitors', 'status_pages'] as $resource) {
            if (ResourceCounters::has($resource)) {
                $resources[$resource] = $limits->summary($resource);
            }
        }

        return [
            ...$resources,
            'checks_this_month' => (new UsageTracker($command->organization))->getCurrentPeriodTotal('checks'),
            'min_interval_seconds' => $limits->minIntervalSeconds(),
            'check_retention_days' => $limits->checkRetentionDays(),
            'features' => [
                'heartbeat_monitors' => $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS),
                'status_page_branding' => $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_BRANDING),
            ],
        ];
    }
}
