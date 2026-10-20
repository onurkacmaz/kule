<?php

namespace Features\Monitoring\CreateMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Support\Str;
use InvalidArgumentException;

class CreateMonitorHandler
{
    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(CreateMonitor $command): Monitor
    {
        $limits = new MonitoringLimits($command->organization);
        $isHeartbeat = $command->type === MonitorType::HEARTBEAT;

        if ($isHeartbeat && ! $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS)) {
            throw new InvalidArgumentException('Heartbeat monitors are not included in your plan.', 402);
        }

        $monitor = new Monitor([
            ...$command->attributes,
            'organization_id' => $command->organization->id,
            'created_by' => $command->creator->id,
            'type' => $command->type,
            'interval_seconds' => $command->attributes['interval_seconds']
                ?? max((int) config('monitoring.defaults.min_interval_seconds', 300), $limits->minIntervalSeconds()),
        ]);

        if ($isHeartbeat) {
            $monitor->url = null;
            $monitor->heartbeat_token = Str::random(48);
            // A missed ping is already a failure; do not wait for a second one.
            $monitor->failure_threshold = $command->attributes['failure_threshold'] ?? 1;
            $monitor->next_check_at = $monitor->nextCheckFrom(now());
        } else {
            // Check new HTTP monitors on the next scheduler run.
            $monitor->next_check_at = now();
        }

        $monitor->save();

        return $monitor->fresh();
    }
}
