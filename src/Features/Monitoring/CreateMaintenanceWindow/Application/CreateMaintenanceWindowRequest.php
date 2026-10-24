<?php

namespace Features\Monitoring\CreateMaintenanceWindow\Application;

use Features\Monitoring\Shared\Support\MaintenanceWindowEditor;
use Illuminate\Foundation\Http\FormRequest;

class CreateMaintenanceWindowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return MaintenanceWindowEditor::rules(creating: true);
    }
}
