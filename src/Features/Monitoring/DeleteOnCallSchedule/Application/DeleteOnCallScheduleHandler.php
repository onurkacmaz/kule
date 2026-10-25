<?php

namespace Features\Monitoring\DeleteOnCallSchedule\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Support\OnCallScheduleEditor;

class DeleteOnCallScheduleHandler
{
    public function __construct(
        private readonly OnCallScheduleEditor $editor
    ) {}

    public function __invoke(DeleteOnCallSchedule $command): void
    {
        /** @var OnCallSchedule $model */
        $model = OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->id);

        $this->editor->delete($model);
    }
}
