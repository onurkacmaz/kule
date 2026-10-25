<?php

namespace Features\Monitoring\CreateEscalationPolicy\Application;

use Features\Monitoring\Shared\Support\EscalationPolicyEditor;
use Illuminate\Foundation\Http\FormRequest;

class CreateEscalationPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return EscalationPolicyEditor::rules(creating: true);
    }
}
