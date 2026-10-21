<?php

namespace Features\Monitoring\PauseMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class PauseMonitorController
{
    /**
     * Pause a monitor.
     *
     * Paused monitors are not checked and ignore heartbeats.
     */
    public function __invoke(string $monitorId, PauseMonitorHandler $handler): JsonResource
    {
        $monitor = $handler(
            command: new PauseMonitor(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
            )
        );

        return (new MonitorResource($monitor))->additional([
            'status' => 'success',
            'message' => __('Monitor paused successfully'),
        ]);
    }
}
