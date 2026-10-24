<?php

namespace Features\Monitoring\GetOnCallSchedules\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\OnCallScheduleResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class GetOnCallSchedulesController
{
    /**
     * List the organization's on-call schedules.
     */
    public function __invoke(GetOnCallSchedulesHandler $handler): JsonResource
    {
        return OnCallScheduleResource::collection($handler(new GetOnCallSchedules(TenantContext::getOrganization())))->additional([
            'status' => 'success',
            'message' => __('On-call schedules fetched successfully'),
        ]);
    }
}
