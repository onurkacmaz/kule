<?php

namespace Features\Monitoring\UpdateMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class UpdateMonitorController
{
    /**
     * Update a monitor.
     *
     * The type of a monitor cannot be changed.
     */
    public function __invoke(UpdateMonitorRequest $request, string $monitorId, UpdateMonitorHandler $handler): JsonResource
    {
        $monitor = $handler(
            command: new UpdateMonitor(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
                data: $request->validated(),
            )
        );

        return (new MonitorResource($monitor))->additional([
            'status' => 'success',
            'message' => __('Monitor updated successfully'),
        ]);
    }
}
