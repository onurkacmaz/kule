<?php

namespace Features\Monitoring\PublishPostmortem\Application;

use Illuminate\Foundation\Http\FormRequest;

class PublishPostmortemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'postmortem' => ['present', 'nullable', 'string', 'max:20000'],
            'published' => ['sometimes', 'boolean'],
        ];
    }
}
