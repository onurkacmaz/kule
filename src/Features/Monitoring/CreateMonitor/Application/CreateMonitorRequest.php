<?php

namespace Features\Monitoring\CreateMonitor\Application;

use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\MonitorRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Infrastructure\Tenant\TenantContext;

class CreateMonitorRequest extends FormRequest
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
        return MonitorRules::rules(
            creating: true,
            type: MonitorType::tryFrom((string) $this->input('type', MonitorType::HTTP->value)),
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
        return MonitorRules::minIntervalSeconds(
            TenantContext::getOrganization(),
            MonitorType::tryFrom((string) $this->input('type', MonitorType::HTTP->value)),
        );
    }
}
