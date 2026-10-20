<?php

namespace Features\Monitoring\UpdateMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\MonitorRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Infrastructure\Tenant\TenantContext;

class UpdateMonitorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        // The type of a monitor cannot change; it decides which fields apply.
        $organizationId = TenantContext::getOrganizationId();
        $monitorId = $this->route('monitor');

        $monitor = $organizationId && is_string($monitorId)
            ? Monitor::query()->forOrganization($organizationId)->find($monitorId)
            : null;

        return MonitorRules::rules(
            creating: false,
            type: $monitor?->type,
            minIntervalSeconds: $this->minIntervalSeconds(),
        );
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return MonitorRules::messages($this->minIntervalSeconds());
    }

    private function minIntervalSeconds(): int
    {
        return MonitorRules::minIntervalSeconds(TenantContext::getOrganization());
    }
}
