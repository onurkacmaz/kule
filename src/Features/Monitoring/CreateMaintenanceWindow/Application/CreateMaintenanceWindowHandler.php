<?php

namespace Features\Monitoring\CreateMaintenanceWindow\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Shared\Support\MaintenanceWindowEditor;
use Illuminate\Validation\ValidationException;

class CreateMaintenanceWindowHandler
{
    public function __construct(
        private readonly MaintenanceWindowEditor $editor
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(CreateMaintenanceWindow $command): MaintenanceWindow
    {
        return $this->editor->save($command->organization, new MaintenanceWindow, $command->data, $command->creator->id);
    }
}
