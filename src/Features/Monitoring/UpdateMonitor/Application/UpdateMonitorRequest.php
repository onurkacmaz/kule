<?php

namespace Features\Monitoring\UpdateMonitor\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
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
            minIntervalSeconds: $this->minIntervalSeconds($monitor?->type),
        );
    }

    /**
     * A secret fill's value is write-only: the form never receives it, so a
     * blank value on update means "keep what is saved" rather than a new value.
     */
    protected function prepareForValidation(): void
    {
        $organizationId = TenantContext::getOrganizationId();
        $monitorId = $this->route('monitor');
        $monitor = $organizationId && is_string($monitorId)
            ? Monitor::query()->forOrganization($organizationId)->find($monitorId)
            : null;

        if (! $monitor?->isBrowser() || ! is_array($steps = $this->input('browser_steps'))) {
            return;
        }

        foreach ($steps as $index => $step) {
            if (! is_array($step)
                || ($step['type'] ?? null) !== 'fill'
                || ($step['secret'] ?? false) !== true
                // Empty strings are converted to null before validation.
                || ! in_array($step['value'] ?? null, ['', null], true)) {
                continue;
            }

            $saved = collect((array) $monitor->browser_steps)->first(
                fn (mixed $old): bool => is_array($old)
                    && ($old['type'] ?? null) === 'fill'
                    && ($old['secret'] ?? false) === true
                    && ($old['selector'] ?? null) === ($step['selector'] ?? null)
                    && filled($old['value'] ?? null),
            );

            if ($saved !== null) {
                $steps[$index]['value'] = $saved['value'];
            }
        }

        $this->merge(['browser_steps' => $steps]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return MonitorRules::messages($this->minIntervalSeconds($this->monitorType()));
    }

    private function minIntervalSeconds(?MonitorType $type = null): int
    {
        return MonitorRules::minIntervalSeconds(TenantContext::getOrganization(), $type ?? $this->monitorType());
    }

    /**
     * The type of the monitor being updated, from the route binding.
     */
    private function monitorType(): ?MonitorType
    {
        $organizationId = TenantContext::getOrganizationId();
        $monitorId = $this->route('monitor');

        $monitor = $organizationId && is_string($monitorId)
            ? Monitor::query()->forOrganization($organizationId)->find($monitorId)
            : null;

        return $monitor?->type;
    }
}
