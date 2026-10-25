<?php

namespace Features\Monitoring\GetMaintenanceWindows\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MaintenanceWindowResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Maintenance windows')]
class GetMaintenanceWindowsController
{
    /**
     * List maintenance windows.
     *
     * Without `status`, the current and upcoming ones and those of the last
     * 30 days. `status` is `scheduled`, `in_progress` or `completed`.
     */
    public function __invoke(GetMaintenanceWindowsRequest $request, GetMaintenanceWindowsHandler $handler): JsonResource
    {
        $windows = $handler(new GetMaintenanceWindows(
            organization: TenantContext::getOrganization(),
            status: $request->validated('status'),
        ));

        return MaintenanceWindowResource::collection($windows)->additional([
            'status' => 'success',
            'message' => __('Maintenance windows fetched successfully'),
        ]);
    }
}
