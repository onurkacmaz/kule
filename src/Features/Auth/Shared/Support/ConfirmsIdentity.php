<?php

namespace Features\Auth\Shared\Support;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * For form requests of sensitive actions: the current password is required
 * unless the API token was confirmed recently (see IdentityConfirmation), so
 * accounts without a password can perform them too. A password that is sent
 * is still checked.
 *
 * @mixin FormRequest
 */
trait ConfirmsIdentity
{
    protected function identityConfirmed(): bool
    {
        return IdentityConfirmation::isConfirmed($this->user()?->currentAccessToken());
    }

    /**
     * @return array<int, mixed>
     */
    protected function currentPasswordRules(?\Closure $needed = null): array
    {
        return [
            Rule::requiredIf(fn () => ! $this->identityConfirmed() && ($needed === null || $needed())),
            'nullable',
            'string',
            'current_password:sanctum',
        ];
    }
}
