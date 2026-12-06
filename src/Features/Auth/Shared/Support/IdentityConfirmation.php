<?php

namespace Features\Auth\Shared\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * "Sudo mode": a recent proof of identity, attached to the API token it was
 * made with. A stolen token alone therefore cannot change the e-mail, remove
 * a sign-in method or delete the account.
 */
final class IdentityConfirmation
{
    public static function confirm(PersonalAccessToken $token): CarbonImmutable
    {
        $until = CarbonImmutable::now()->addMinutes(self::ttl());

        Cache::put(self::key($token), $until->getTimestamp(), $until);

        return $until;
    }

    /**
     * Only real API tokens can be confirmed: a transient (session or test)
     * token never counts as confirmed.
     */
    public static function isConfirmed(mixed $token): bool
    {
        if (! $token instanceof PersonalAccessToken) {
            return false;
        }

        $until = Cache::get(self::key($token));

        return is_int($until) && $until > CarbonImmutable::now()->getTimestamp();
    }

    private static function key(PersonalAccessToken $token): string
    {
        return 'auth-confirmed:'.$token->getKey();
    }

    private static function ttl(): int
    {
        return max(1, (int) config('auth.confirmation.ttl', 10));
    }
}
