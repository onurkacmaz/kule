<?php

namespace Features\StatusPage\UpdateStatusPage\Application;

use Features\StatusPage\Shared\Support\StatusPageRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateStatusPageRequest extends FormRequest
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
        return StatusPageRules::rules(creating: false, ignoreId: $this->route('statusPage'));
    }
}
