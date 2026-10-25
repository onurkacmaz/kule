<?php

namespace Features\Monitoring\UpdateMaintenanceWindow\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MaintenanceWindowResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Maintenance windows')]
class UpdateMaintenanceWindowController
{
    /**
     * Update a maintenance window, e.g. to end it early.
     */
    public function __invoke(UpdateMaintenanceWindowRequest $request, string $maintenanceWindowId, UpdateMaintenanceWindowHandler $handler): JsonResource
    {
        $window = $handler(new UpdateMaintenanceWindow(TenantContext::getOrganization(), $maintenanceWindowId, $request->validated()));

        return (new MaintenanceWindowResource($window))->additional([
            'status' => 'success',
            'message' => __('Maintenance window updated successfully'),
        ]);
    }
}
