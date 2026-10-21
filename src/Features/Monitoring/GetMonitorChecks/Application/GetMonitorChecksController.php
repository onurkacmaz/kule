<?php

namespace Features\Monitoring\GetMonitorChecks\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorCheckResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitorChecksController
{
    /**
     * List the check history of a monitor, newest first.
     *
     * History is kept for the retention period of the organization's plan.
     */
    public function __invoke(GetMonitorChecksRequest $request, string $monitorId, GetMonitorChecksHandler $handler): JsonResource
    {
        $checks = $handler(
            command: new GetMonitorChecks(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
                status: $request->validated('status'),
                page: Pagination::page($request),
                perPage: Pagination::perPage($request, 50),
            )
        );

        return $checks->toResourceCollection(MonitorCheckResource::class)->additional([
            'status' => 'success',
            'message' => __('Checks fetched successfully'),
        ]);
    }
}
