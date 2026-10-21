<?php

namespace Features\Monitoring\GetMonitorUptime\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitorUptimeController
{
    /**
     * Daily availability of a monitor.
     *
     * Returns one entry per day for the last `days` days (1-90, default 30),
     * in the organization's timezone.
     */
    public function __invoke(GetMonitorUptimeRequest $request, string $monitorId, GetMonitorUptimeHandler $handler): JsonResponse
    {
        $uptime = $handler(
            command: new GetMonitorUptime(
                organization: TenantContext::getOrganization(),
                monitorId: $monitorId,
                days: (int) $request->validated('days', 30),
            )
        );

        return response()->json([
            'status' => 'success',
            'message' => __('Uptime fetched successfully'),
            'data' => $uptime,
        ]);
    }
}
