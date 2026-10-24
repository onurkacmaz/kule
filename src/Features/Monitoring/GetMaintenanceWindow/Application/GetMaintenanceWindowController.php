<?php

namespace Features\Monitoring\GetMaintenanceWindow\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MaintenanceWindowResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Maintenance windows')]
class GetMaintenanceWindowController
{
    /**
     * Get a maintenance window.
     */
    public function __invoke(string $maintenanceWindowId, GetMaintenanceWindowHandler $handler): JsonResource
    {
        $window = $handler(new GetMaintenanceWindow(TenantContext::getOrganization(), $maintenanceWindowId));

        return (new MaintenanceWindowResource($window))->additional([
            'status' => 'success',
            'message' => __('Maintenance window fetched successfully'),
        ]);
    }
}
