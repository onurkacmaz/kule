<?php

namespace Features\Monitoring\UpdateMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

class UpdateMonitorHandler
{
    /**
     * Settings whose change makes the next check due right away.
     */
    private const array CHECK_SETTINGS = ['url', 'method', 'expected_status', 'keyword', 'timeout_seconds', 'interval_seconds'];

    public function __invoke(UpdateMonitor $command): Monitor
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        $monitor->fill($command->data);

        if (! $monitor->is_paused) {
            if ($monitor->isHeartbeat() && $monitor->isDirty(['interval_seconds', 'heartbeat_grace_seconds'])) {
                $monitor->next_check_at = $monitor->nextCheckFrom($monitor->last_heartbeat_at ?? now());
            } elseif (! $monitor->isHeartbeat() && $monitor->isDirty(self::CHECK_SETTINGS)) {
                $monitor->next_check_at = now();
            }
        }

        $monitor->save();

        return $monitor->fresh();
    }
}
