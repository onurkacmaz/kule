<?php

namespace Features\Monitoring\GetCheckScreenshot\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;

class GetCheckScreenshotHandler
{
    /**
     * The stored path of the check's screenshot, or null when the check or
     * its screenshot does not exist in this organization.
     */
    public function __invoke(GetCheckScreenshot $command): ?string
    {
        $monitor = Monitor::query()->forOrganization($command->organization->id)->find($command->monitorId);

        if (! $monitor) {
            return null;
        }

        /** @var MonitorCheck|null $check */
        $check = MonitorCheck::query()
            ->forOrganization($command->organization->id)
            ->where('monitor_id', $monitor->id)
            ->find($command->checkId);

        return $check?->screenshot_path;
    }
}
