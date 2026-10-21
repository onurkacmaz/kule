<?php

namespace Features\Monitoring\GetMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitorController
{
    /**
     * Get a monitor with its availability over the last 24 hours, 7 and 30 days.
     *
     * Response time percentiles are included when the organization enabled
     * the `advanced_analytics` feature flag.
     */
    public function __invoke(string $monitorId, GetMonitorHandler $handler): JsonResource
    {
        [$monitor, $stats] = $handler(
            command: new GetMonitor(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
            )
        );

        return (new MonitorResource($monitor))->withStats($stats)->additional([
            'status' => 'success',
            'message' => __('Monitor fetched successfully'),
        ]);
    }
}
