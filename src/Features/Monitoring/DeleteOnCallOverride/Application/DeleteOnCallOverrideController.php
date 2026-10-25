<?php

namespace Features\Monitoring\DeleteOnCallOverride\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class DeleteOnCallOverrideController
{
    /**
     * Delete an on-call override.
     */
    public function __invoke(string $onCallScheduleId, string $overrideId, DeleteOnCallOverrideHandler $handler): Response
    {
        $handler(new DeleteOnCallOverride(TenantContext::getOrganization(), $onCallScheduleId, $overrideId));

        return response()->noContent();
    }
}
