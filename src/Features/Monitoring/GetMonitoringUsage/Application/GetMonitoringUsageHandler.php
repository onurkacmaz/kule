<?php

namespace Features\Monitoring\GetMonitoringUsage\Application;

use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\BrowserRunnerClient;
use Features\Monitoring\Shared\Support\CheckRegions;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\NetworkProbe;
use Features\Subscription\Shared\Support\UsageTracker;

class GetMonitoringUsageHandler
{
    public function __invoke(GetMonitoringUsage $command): array
    {
        $limits = new MonitoringLimits($command->organization);

        $resources = [];

        foreach (['monitors', 'browser_monitors', 'status_pages', 'notification_channels'] as $resource) {
            if (UsageTracker::hasCounter($resource)) {
                $resources[$resource] = $limits->summary($resource);
            }
        }

        $availableTypes = collect(MonitorType::cases())
            ->filter(fn (MonitorType $type): bool => match ($type) {
                MonitorType::HEARTBEAT => $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS),
                MonitorType::API_FLOW => $limits->hasFeature(MonitoringLimits::FEATURE_MULTI_STEP_CHECKS),
                MonitorType::PING => NetworkProbe::pingAvailable(),
                MonitorType::BROWSER => $limits->hasFeature(MonitoringLimits::FEATURE_BROWSER_CHECKS) && BrowserRunnerClient::available(),
                default => true,
            })
            ->map(fn (MonitorType $type): string => $type->value)
            ->values()
            ->all();

        return [
            ...$resources,
            'available_types' => $availableTypes,
            'checks_this_month' => (new UsageTracker($command->organization))->getCurrentPeriodTotal('checks'),
            'min_interval_seconds' => $limits->minIntervalSeconds(),
            'check_retention_days' => $limits->checkRetentionDays(),
            'ping_available' => NetworkProbe::pingAvailable(),
            'browser_available' => BrowserRunnerClient::available(),
            'regions' => collect(CheckRegions::all())->map(fn (string $name, string $id) => ['id' => $id, 'name' => $name])->values()->all(),
            'features' => [
                'heartbeat_monitors' => $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS),
                'browser_checks' => $limits->hasFeature(MonitoringLimits::FEATURE_BROWSER_CHECKS),
                'multi_step_checks' => $limits->hasFeature(MonitoringLimits::FEATURE_MULTI_STEP_CHECKS),
                'status_page_branding' => $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_BRANDING),
                'status_page_custom_domain' => $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_CUSTOM_DOMAIN),
                'advanced_alert_channels' => $limits->hasFeature(MonitoringLimits::FEATURE_ADVANCED_ALERT_CHANNELS),
                'status_page_subscribers' => $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_SUBSCRIBERS),
                'status_page_private' => $limits->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_PRIVATE),
                'ai_incident_summary' => $limits->hasFeature(MonitoringLimits::FEATURE_AI_INCIDENT_SUMMARY),
            ],
            'ai_available' => ! empty((string) config('monitoring.ai.api_key', ''))
                && $limits->hasFeature(MonitoringLimits::FEATURE_AI_INCIDENT_SUMMARY),
        ];
    }
}
