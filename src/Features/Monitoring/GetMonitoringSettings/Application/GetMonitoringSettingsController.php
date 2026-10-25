<?php

namespace Features\Monitoring\GetMonitoringSettings\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitoringSetting;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitoringSettingsController
{
    /**
     * The organization's monitoring settings: `weekly_report` e-mails the
     * team a summary every Monday at 8:00 in the organization's timezone.
     */
    public function __invoke(): JsonResponse
    {
        $settings = MonitoringSetting::for(TenantContext::getOrganizationId());

        return response()->json([
            'status' => 'success',
            'message' => __('Monitoring settings fetched successfully'),
            'data' => ['weekly_report' => $settings->weekly_report],
        ]);
    }
}
