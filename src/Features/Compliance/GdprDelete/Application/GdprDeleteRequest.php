<?php

namespace Features\Compliance\GdprDelete\Application;

use Features\Auth\Shared\Support\ConfirmsIdentity;
use Illuminate\Foundation\Http\FormRequest;

class GdprDeleteRequest extends FormRequest
{
    use ConfirmsIdentity;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Immediate, irreversible deletion requires the current password or a
     * recent identity confirmation.
     */
    public function rules(): array
    {
        return [
            'password' => $this->currentPasswordRules(),
        ];
    }
}
