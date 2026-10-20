<?php

namespace Features\Monitoring\ResumeMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

class ResumeMonitorHandler
{
    public function __invoke(ResumeMonitor $command): Monitor
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        if (! $monitor->is_paused) {
            return $monitor;
        }

        $monitor->forceFill([
            'is_paused' => false,
            // HTTP monitors are checked right away; heartbeats get a full
            // interval to send their first ping.
            'next_check_at' => $monitor->isHeartbeat() ? $monitor->nextCheckFrom(now()) : now(),
        ])->save();

        return $monitor;
    }
}
