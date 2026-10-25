<?php

namespace Features\Monitoring\GetMaintenanceWindows\Application;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GetMaintenanceWindowsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['scheduled', 'in_progress', 'completed'])],
        ];
    }
}
