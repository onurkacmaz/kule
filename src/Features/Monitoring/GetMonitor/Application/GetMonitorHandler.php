<?php

namespace Features\Monitoring\GetMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\SloCalculator;
use Features\Monitoring\Shared\Support\UptimeCalculator;

class GetMonitorHandler
{
    public function __construct(
        private readonly UptimeCalculator $calculator
    ) {}

    /**
     * @return array{0: Monitor, 1: array<string, mixed>}
     */
    public function __invoke(GetMonitor $command): array
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->with('notificationChannels:id')->findOrFail($command->monitorId);

        $now = now();

        $stats = [
            'last_24h' => $this->calculator->stats($monitor, $now->copy()->subDay(), $now),
            'last_7d' => $this->calculator->stats($monitor, $now->copy()->subDays(7), $now),
            'last_30d' => $this->calculator->stats($monitor, $now->copy()->subDays(30), $now),
        ];

        // The boilerplate's "advanced_analytics" organization flag unlocks
        // response time percentiles.
        if ((new OrganizationPreferences($command->organization))->featureEnabled('advanced_analytics')) {
            $stats['response_time_percentiles_7d'] = $this->calculator->percentiles($monitor, $now->copy()->subDays(7), $now);
        }

        if ($slo = app(SloCalculator::class)->budget($monitor)) {
            $stats['slo'] = $slo;
        }

        return [$monitor, $stats];
    }
}
