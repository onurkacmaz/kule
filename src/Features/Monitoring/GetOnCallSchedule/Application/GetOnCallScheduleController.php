<?php

namespace Features\Monitoring\GetOnCallSchedule\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\OnCallScheduleResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class GetOnCallScheduleController
{
    /**
     * Get a on-call schedule.
     */
    public function __invoke(string $onCallScheduleId, GetOnCallScheduleHandler $handler): JsonResource
    {
        return (new OnCallScheduleResource($handler(new GetOnCallSchedule(TenantContext::getOrganization(), $onCallScheduleId))))->additional([
            'status' => 'success',
            'message' => __('On-call schedule fetched successfully'),
        ]);
    }
}
