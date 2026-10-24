<?php

namespace Features\Monitoring\DeleteMaintenanceWindow\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Shared\Support\MaintenanceWindowEditor;

class DeleteMaintenanceWindowHandler
{
    public function __construct(
        private readonly MaintenanceWindowEditor $editor
    ) {}

    public function __invoke(DeleteMaintenanceWindow $command): void
    {
        /** @var MaintenanceWindow $window */
        $window = MaintenanceWindow::query()->forOrganization($command->organization->id)->findOrFail($command->windowId);

        $this->editor->delete($window);
    }
}
