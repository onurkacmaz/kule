<?php

namespace Features\Monitoring\ResumeMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;

#[Group('Monitors')]
class ResumeMonitorController
{
    /**
     * Resume a paused monitor.
     *
     * Answers `402` when the plan does not cover it (more active monitors
     * than the plan allows, or a heartbeat monitor without the feature).
     */
    public function __invoke(string $monitorId, ResumeMonitorHandler $handler): JsonResource|JsonResponse
    {
        try {
            $monitor = $handler(
                command: new ResumeMonitor(
                    organization: TenantContext::getOrganization(),
                    monitorId: $monitorId,
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::make($e->getMessage(), 402, ['upgrade_required' => true]);
        }

        return (new MonitorResource($monitor))->additional([
            'status' => 'success',
            'message' => __('Monitor resumed successfully'),
        ]);
    }
}
