<?php

namespace Features\Monitoring\DeleteMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

class DeleteMonitorHandler
{
    public function __invoke(DeleteMonitor $command): void
    {
        Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId)->delete();
    }
}
