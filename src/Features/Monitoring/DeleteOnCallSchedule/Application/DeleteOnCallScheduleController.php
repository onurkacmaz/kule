<?php

namespace Features\Monitoring\DeleteOnCallSchedule\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class DeleteOnCallScheduleController
{
    /**
     * Delete a on-call schedule.
     */
    public function __invoke(string $onCallScheduleId, DeleteOnCallScheduleHandler $handler): Response
    {
        $handler(new DeleteOnCallSchedule(TenantContext::getOrganization(), $onCallScheduleId));

        return response()->noContent();
    }
}
