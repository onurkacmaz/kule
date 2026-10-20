<?php

namespace Features\Monitoring\ResumeMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class ResumeMonitorController
{
    /**
     * Resume a paused monitor.
     */
    public function __invoke(string $monitorId, ResumeMonitorHandler $handler): JsonResource
    {
        $monitor = $handler(
            command: new ResumeMonitor(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
            )
        );

        return (new MonitorResource($monitor))->additional([
            'status' => 'success',
            'message' => 'Monitor resumed successfully',
        ]);
    }
}
