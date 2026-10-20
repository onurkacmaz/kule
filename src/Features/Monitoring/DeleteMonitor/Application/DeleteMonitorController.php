<?php

namespace Features\Monitoring\DeleteMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class DeleteMonitorController
{
    /**
     * Delete a monitor.
     *
     * Its check history and incidents are kept with the deleted monitor.
     */
    public function __invoke(string $monitorId, DeleteMonitorHandler $handler): Response
    {
        $handler(
            command: new DeleteMonitor(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
            )
        );

        return response()->noContent();
    }
}
