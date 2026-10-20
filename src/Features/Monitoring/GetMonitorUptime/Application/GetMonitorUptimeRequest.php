<?php

namespace Features\Monitoring\GetMonitorUptime\Application;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class GetMonitorUptimeRequest extends FormRequest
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
            'days' => ['sometimes', 'integer', 'between:1,90'],
        ];
    }
}
