<?php

namespace Features\Monitoring\DeleteMaintenanceWindow\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Maintenance windows')]
class DeleteMaintenanceWindowController
{
    /**
     * Delete a maintenance window.
     */
    public function __invoke(string $maintenanceWindowId, DeleteMaintenanceWindowHandler $handler): Response
    {
        $handler(new DeleteMaintenanceWindow(TenantContext::getOrganization(), $maintenanceWindowId));

        return response()->noContent();
    }
}
