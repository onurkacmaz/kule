<?php

namespace Features\Monitoring\RotateOnCallIcalToken\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;

class RotateOnCallIcalTokenHandler
{
    public function __invoke(RotateOnCallIcalToken $command): string
    {
        /** @var OnCallSchedule $schedule */
        $schedule = OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->id);
        $schedule->ical_token = null;

        return $schedule->icalToken();
    }
}
