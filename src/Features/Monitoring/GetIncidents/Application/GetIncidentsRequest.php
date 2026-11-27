<?php

namespace Features\Monitoring\GetIncidents\Application;

use Features\Monitoring\Shared\Enums\IncidentStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetIncidentsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Laravel's boolean rule takes 1 and 0, not "true" and "false": accept both
     * spellings in the query string, and leave anything else to fail validation.
     */
    protected function prepareForValidation(): void
    {
        $value = filter_var($this->query('include_deleted'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($this->query->has('include_deleted') && $value !== null) {
            $this->merge(['include_deleted' => $value]);
        }
    }

    /**
     * @return array<string, ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::enum(IncidentStatus::class)],
            'monitor_id' => ['sometimes', 'uuid'],
            'include_deleted' => ['sometimes', 'boolean'],
        ];
    }
}
