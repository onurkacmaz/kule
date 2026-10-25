<?php

namespace Features\Monitoring\CreateOnCallSchedule\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\OnCallScheduleResource;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;

#[Group('On-call schedules')]
class CreateOnCallScheduleController
{
    /**
     * Create a on-call schedule.
     */
    public function __invoke(CreateOnCallScheduleRequest $request, CreateOnCallScheduleHandler $handler): JsonResponse
    {
        return (new OnCallScheduleResource($handler(new CreateOnCallSchedule(TenantContext::getOrganization(), $request->user(), $request->validated()))))->additional([
            'status' => 'success',
            'message' => __('On-call schedule created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
