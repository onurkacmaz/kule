<?php

namespace Features\Monitoring\GetOnCallIcalLink\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Support\IcalendarFeedUrl;

class GetOnCallIcalLinkHandler
{
    /**
     * The link already handed out, or null when the schedule has none yet. Never creates or rotates a token.
     */
    public function __invoke(GetOnCallIcalLink $command): ?string
    {
        /** @var OnCallSchedule $schedule */
        $schedule = OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->id);

        return $schedule->ical_token === null ? null : IcalendarFeedUrl::for($schedule->ical_token);
    }
}
