<?php

namespace Features\Monitoring\UpdateOnCallSchedule\Application;

use Features\Monitoring\Shared\Support\OnCallScheduleEditor;
use Illuminate\Foundation\Http\FormRequest;

class UpdateOnCallScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return OnCallScheduleEditor::rules(creating: false);
    }
}
