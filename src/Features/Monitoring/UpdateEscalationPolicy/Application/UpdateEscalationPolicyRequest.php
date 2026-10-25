<?php

namespace Features\Monitoring\UpdateEscalationPolicy\Application;

use Features\Monitoring\Shared\Support\EscalationPolicyEditor;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEscalationPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return EscalationPolicyEditor::rules(creating: false);
    }
}
