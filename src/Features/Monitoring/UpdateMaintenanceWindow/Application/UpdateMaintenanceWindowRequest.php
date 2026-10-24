<?php

namespace Features\Monitoring\UpdateMaintenanceWindow\Application;

use Features\Monitoring\Shared\Support\MaintenanceWindowEditor;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMaintenanceWindowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return MaintenanceWindowEditor::rules(creating: false);
    }
}
