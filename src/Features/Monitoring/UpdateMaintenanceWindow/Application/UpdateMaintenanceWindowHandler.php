<?php

namespace Features\Monitoring\UpdateMaintenanceWindow\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Shared\Support\MaintenanceWindowEditor;
use Illuminate\Validation\ValidationException;

class UpdateMaintenanceWindowHandler
{
    public function __construct(
        private readonly MaintenanceWindowEditor $editor
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(UpdateMaintenanceWindow $command): MaintenanceWindow
    {
        /** @var MaintenanceWindow $window */
        $window = MaintenanceWindow::query()->forOrganization($command->organization->id)->findOrFail($command->windowId);

        return $this->editor->save($command->organization, $window, $command->data);
    }
}
