<?php

namespace Features\Auth\Register\Application;

use App\Models\Invitation;
use App\Models\User;

/**
 * Who may create an account (auth.registration). On an invite-only instance:
 * the first account, then only people with an open invitation. Applies to
 * every way of signing up (password and social providers).
 */
final class RegistrationPolicy
{
    public static function allows(?string $email): bool
    {
        if (config('auth.registration') !== 'invite-only') {
            return true;
        }

        if (! User::query()->exists()) {
            return true;
        }

        return $email !== null && $email !== ''
            && Invitation::query()->open()->where('email', User::normalizeEmail($email))->exists();
    }

    public static function refusal(): string
    {
        return __('Sign-up on this instance is by invitation only.');
    }
}
