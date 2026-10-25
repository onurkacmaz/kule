<?php

namespace Features\Monitoring\GetMonitorPerformance\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\PerformanceStats;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitorPerformanceController
{
    /**
     * Response time percentiles of a monitor.
     *
     * `period` is `24h` (hourly buckets, the default), `7d` (6-hour buckets)
     * or `30d` (daily buckets). Each bucket has the p50, p95 and p99 response
     * times of successful checks, overall and per region.
     */
    public function __invoke(GetMonitorPerformanceRequest $request, string $monitorId, PerformanceStats $stats): JsonResponse
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization(TenantContext::getOrganization()->id)->findOrFail($monitorId);

        return response()->json([
            'status' => 'success',
            'message' => __('Performance fetched successfully'),
            'data' => $stats->forMonitor($monitor, (string) $request->validated('period', '24h')),
        ]);
    }
}
