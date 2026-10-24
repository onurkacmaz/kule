<?php

namespace Features\Monitoring\UpdateOnCallSchedule\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\OnCallScheduleResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class UpdateOnCallScheduleController
{
    /**
     * Update a on-call schedule.
     */
    public function __invoke(UpdateOnCallScheduleRequest $request, string $onCallScheduleId, UpdateOnCallScheduleHandler $handler): JsonResource
    {
        return (new OnCallScheduleResource($handler(new UpdateOnCallSchedule(TenantContext::getOrganization(), $onCallScheduleId, $request->validated()))))->additional([
            'status' => 'success',
            'message' => __('On-call schedule updated successfully'),
        ]);
    }
}
