<?php

namespace Features\Monitoring\GetOnCallSchedule\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;

class GetOnCallScheduleHandler
{
    public function __invoke(GetOnCallSchedule $command): OnCallSchedule
    {
        /** @var OnCallSchedule */
        return OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->id);
    }
}
