<?php

namespace Features\Monitoring\GetMonitorChecks\Application;

use Features\Monitoring\Shared\Enums\CheckStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetMonitorChecksRequest extends FormRequest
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
            'status' => ['sometimes', Rule::enum(CheckStatus::class)],
        ];
    }
}
