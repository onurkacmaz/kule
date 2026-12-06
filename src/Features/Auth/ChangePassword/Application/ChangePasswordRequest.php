<?php

namespace Features\Auth\ChangePassword\Application;

use Features\Auth\Shared\Support\ConfirmsIdentity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class ChangePasswordRequest extends FormRequest
{
    use ConfirmsIdentity;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * `current_password` may be left out after an identity confirmation; an
     * account without a password sets its first one that way.
     */
    public function rules(): array
    {
        $password = ['required', 'string', Password::min(8), 'max:255', 'confirmed'];

        if ($this->filled('current_password')) {
            $password[] = 'different:current_password';
        }

        return [
            'current_password' => $this->currentPasswordRules(),
            'password' => $password,
        ];
    }
}
