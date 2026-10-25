<?php

namespace Features\Monitoring\GetMonitorPerformance\Application;

use Features\Monitoring\Shared\Support\PerformanceStats;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetMonitorPerformanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['sometimes', Rule::in(array_keys(PerformanceStats::PERIODS))],
        ];
    }
}
