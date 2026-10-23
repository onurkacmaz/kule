<?php

namespace Features\Monitoring\RenameIncident\Application;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RenameIncidentRequest extends FormRequest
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
            // Empty (null) goes back to the monitor's name.
            'title' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
