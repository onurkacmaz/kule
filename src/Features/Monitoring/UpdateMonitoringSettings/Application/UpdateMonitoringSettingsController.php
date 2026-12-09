<?php

namespace Features\Monitoring\UpdateMonitoringSettings\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitoringSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class UpdateMonitoringSettingsController
{
    /**
     * Update the organization's monitoring settings (admins and owners).
     */
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'weekly_report' => ['sometimes', 'boolean'],
            'monthly_report' => ['sometimes', 'boolean'],
        ]);
        $settings = MonitoringSetting::for(TenantContext::getOrganizationId());
        $settings->fill($data)->save();

        return response()->json([
            'status' => 'success',
            'message' => __('Monitoring settings updated successfully'),
            'data' => ['weekly_report' => $settings->weekly_report, 'monthly_report' => $settings->monthly_report],
        ]);
    }
}
