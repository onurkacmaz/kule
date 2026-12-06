<?php

namespace Features\Auth\SocialLogin\Application;

use Illuminate\Foundation\Http\FormRequest;

class CallbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:2000'],
            'state' => ['required', 'string', 'max:100'],
            'redirect_uri' => ['required', 'string', 'max:2000'],
        ];
    }
}
