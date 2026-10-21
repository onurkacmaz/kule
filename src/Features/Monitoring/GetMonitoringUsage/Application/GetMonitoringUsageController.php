<?php

namespace Features\Monitoring\GetMonitoringUsage\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitoringUsageController
{
    /**
     * Monitoring usage and plan limits of the organization.
     *
     * A limit of -1 means unlimited.
     */
    public function __invoke(GetMonitoringUsageHandler $handler): JsonResponse
    {
        $usage = $handler(
            command: new GetMonitoringUsage(
                organization: TenantContext::getOrganization(),
            )
        );

        return response()->json([
            'status' => 'success',
            'message' => __('Monitoring usage fetched successfully'),
            'data' => $usage,
        ]);
    }
}
