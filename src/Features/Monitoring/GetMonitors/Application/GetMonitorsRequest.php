<?php

namespace Features\Monitoring\GetMonitors\Application;

use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetMonitorsRequest extends FormRequest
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
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', Rule::enum(MonitorStatus::class)],
            'type' => ['sometimes', Rule::enum(MonitorType::class)],
            'paused' => ['sometimes', 'boolean'],
            'tag' => ['sometimes', 'string', 'max:30'],
            // Certificate or domain expiring within this many days, or expired; 120 is the longest alert window.
            'expiring_within' => ['sometimes', 'integer', 'between:1,120'],
            // Comma-separated extras; "uptime" adds the last 30 days per monitor.
            'include' => ['sometimes', 'string', 'in:uptime'],
        ];
    }
}
