<?php

namespace Features\Monitoring\PauseMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

class PauseMonitorHandler
{
    public function __invoke(PauseMonitor $command): Monitor
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        $monitor->forceFill(['is_paused' => true])->save();

        return $monitor;
    }
}
