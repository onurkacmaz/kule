<?php

namespace Features\Monitoring\EditIncidentUpdate\Application;

use Features\Monitoring\Shared\Support\IncidentUpdateRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class EditIncidentUpdateRequest extends FormRequest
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
        return IncidentUpdateRules::rules(creating: false);
    }
}
