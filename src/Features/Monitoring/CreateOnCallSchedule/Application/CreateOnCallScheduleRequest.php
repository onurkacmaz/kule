<?php

namespace Features\Monitoring\CreateOnCallSchedule\Application;

use Features\Monitoring\Shared\Support\OnCallScheduleEditor;
use Illuminate\Foundation\Http\FormRequest;

class CreateOnCallScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return OnCallScheduleEditor::rules(creating: true);
    }
}
