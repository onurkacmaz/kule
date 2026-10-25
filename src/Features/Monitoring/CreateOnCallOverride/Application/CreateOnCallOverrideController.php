<?php

namespace Features\Monitoring\CreateOnCallOverride\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\OnCallScheduleResource;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;

#[Group('On-call schedules')]
class CreateOnCallOverrideController
{
    /**
     * Put someone else on call for a while (a day off, a swap). Returns the schedule.
     */
    public function __invoke(string $onCallScheduleId, CreateOnCallOverrideRequest $request, CreateOnCallOverrideHandler $handler): JsonResponse
    {
        return (new OnCallScheduleResource($handler(new CreateOnCallOverride(TenantContext::getOrganization(), $request->user(), $onCallScheduleId, $request->validated()))))->additional([
            'status' => 'success',
            'message' => __('On-call override created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
