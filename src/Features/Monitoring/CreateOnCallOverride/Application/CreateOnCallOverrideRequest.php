<?php

namespace Features\Monitoring\CreateOnCallOverride\Application;

use Illuminate\Foundation\Http\FormRequest;

class CreateOnCallOverrideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'uuid'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at', 'after:now'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
