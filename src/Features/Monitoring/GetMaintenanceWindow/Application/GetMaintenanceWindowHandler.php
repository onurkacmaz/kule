<?php

namespace Features\Monitoring\GetMaintenanceWindow\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;

class GetMaintenanceWindowHandler
{
    public function __invoke(GetMaintenanceWindow $command): MaintenanceWindow
    {
        /** @var MaintenanceWindow */
        return MaintenanceWindow::query()->forOrganization($command->organization->id)->with('monitors:id,name')->findOrFail($command->windowId);
    }
}
