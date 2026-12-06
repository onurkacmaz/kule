<?php

namespace Features\Auth\SocialLogin\Application;

use Illuminate\Foundation\Http\FormRequest;

class LinkAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The ticket from the callback and one proof that the account is the
     * person's own: its `password`, an `email_code` or a `passkey` assertion.
     * A TOTP code alone is not enough here.
     */
    public function rules(): array
    {
        return [
            'ticket' => ['required', 'string', 'max:4000'],
            'password' => ['required_without_all:email_code,passkey', 'prohibits:email_code,passkey', 'string', 'max:255'],
            'email_code' => ['required_without_all:password,passkey', 'prohibits:passkey', 'string', 'max:20'],
            'passkey' => ['required_without_all:password,email_code', 'array'],
            'passkey.challenge_id' => ['required_with:passkey', 'string', 'max:100'],
            'passkey.credential' => ['required_with:passkey', 'array'],
        ];
    }

    /**
     * @return array{password?: string, email_code?: string, passkey?: array<string, mixed>}
     */
    public function proof(): array
    {
        return $this->safe()->only(['password', 'email_code', 'passkey']);
    }
}
