<?php

namespace Features\Monitoring\CreateMaintenanceWindow\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MaintenanceWindowResource;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;

#[Group('Maintenance windows')]
class CreateMaintenanceWindowController
{
    /**
     * Schedule a maintenance window.
     *
     * Between `starts_at` and `ends_at` (31 days at most), the monitors in
     * `monitor_ids` are not checked and do not alert, and their status pages
     * announce the maintenance from 7 days ahead.
     */
    public function __invoke(CreateMaintenanceWindowRequest $request, CreateMaintenanceWindowHandler $handler): JsonResponse
    {
        $window = $handler(new CreateMaintenanceWindow(TenantContext::getOrganization(), $request->user(), $request->validated()));

        return (new MaintenanceWindowResource($window))->additional([
            'status' => 'success',
            'message' => __('Maintenance window created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
