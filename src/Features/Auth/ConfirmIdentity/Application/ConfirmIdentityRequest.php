<?php

namespace Features\Auth\ConfirmIdentity\Application;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmIdentityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Exactly one proof: the password, a TOTP `code`, an `email_code` or a
     * `passkey` assertion (`challenge_id` and `credential`).
     */
    public function rules(): array
    {
        return [
            'password' => ['required_without_all:code,email_code,passkey', 'prohibits:code,email_code,passkey', 'string', 'max:255'],
            'code' => ['required_without_all:password,email_code,passkey', 'prohibits:email_code,passkey', 'string', 'max:20'],
            'email_code' => ['required_without_all:password,code,passkey', 'prohibits:passkey', 'string', 'max:20'],
            'passkey' => ['required_without_all:password,code,email_code', 'array'],
            'passkey.challenge_id' => ['required_with:passkey', 'string', 'max:100'],
            'passkey.credential' => ['required_with:passkey', 'array'],
        ];
    }

    /**
     * @return array{password?: string, code?: string, email_code?: string, passkey?: array<string, mixed>}
     */
    public function proof(): array
    {
        return $this->safe()->only(['password', 'code', 'email_code', 'passkey']);
    }
}
