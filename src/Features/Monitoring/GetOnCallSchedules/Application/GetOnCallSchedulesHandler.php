<?php

namespace Features\Monitoring\GetOnCallSchedules\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Illuminate\Database\Eloquent\Collection;

class GetOnCallSchedulesHandler
{
    /**
     * @return Collection<int, OnCallSchedule>
     */
    public function __invoke(GetOnCallSchedules $command): Collection
    {
        return OnCallSchedule::query()->forOrganization($command->organization->id)->orderBy('name')->get();
    }
}
