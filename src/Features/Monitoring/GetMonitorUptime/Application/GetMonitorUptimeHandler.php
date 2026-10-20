<?php

namespace Features\Monitoring\GetMonitorUptime\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\UptimeCalculator;

class GetMonitorUptimeHandler
{
    public function __construct(
        private readonly UptimeCalculator $calculator
    ) {}

    public function __invoke(GetMonitorUptime $command): array
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        // Days follow the organization's timezone setting.
        $timezone = (new OrganizationPreferences($command->organization))->timezone();
        $days = $this->calculator->daily($monitor, $command->days, $timezone);

        $total = array_sum(array_column($days, 'checks'));
        $failed = array_sum(array_column($days, 'failed'));

        return [
            'monitor_id' => $monitor->id,
            'timezone' => $timezone,
            'uptime_percentage' => $total > 0 ? round(($total - $failed) / $total * 100, 3) : null,
            'checks' => $total,
            'failed' => $failed,
            'days' => $days,
        ];
    }
}
