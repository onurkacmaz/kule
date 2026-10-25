<?php

namespace Features\Monitoring\DeleteOnCallOverride\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;

class DeleteOnCallOverrideHandler
{
    public function __invoke(DeleteOnCallOverride $command): void
    {
        /** @var OnCallSchedule $schedule */
        $schedule = OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->scheduleId);

        $schedule->overrides()->findOrFail($command->overrideId)->delete();
    }
}
