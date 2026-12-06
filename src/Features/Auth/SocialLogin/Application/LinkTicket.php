<?php

namespace Features\Auth\SocialLogin\Application;

use App\Models\User;
use Features\Auth\SocialLogin\Infrastructure\ProviderUser;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * A short-lived, single-use token that remembers which provider account
 * wants to be linked to which user while the person proves the account is
 * theirs.
 */
final class LinkTicket
{
    public const string PURPOSE = 'social-link';

    public const int TTL_MINUTES = 10;

    public static function issue(User $user, ProviderUser $account): string
    {
        $jti = (string) Str::uuid();

        // The JWT is signed, not encrypted: the provider account stays on the
        // server and the ticket only names it.
        Cache::put(self::accountKey($jti), [
            'provider' => $account->provider,
            'provider_user_id' => $account->id,
            'provider_email' => $account->email,
            'provider_name' => $account->name,
        ], now()->addMinutes(self::TTL_MINUTES));

        $payload = $user->jwtPayload(self::PURPOSE, ['jti' => $jti], self::TTL_MINUTES);
        unset($payload['name'], $payload['email']);

        return JWT::encode($payload, User::jwtSecret(), 'HS256');
    }

    /**
     * @return array{user: User, account: ProviderUser, jti: string}
     *
     * @throws InvalidLinkTicketException
     */
    public static function read(string $jwt): array
    {
        JWT::$timestamp = now()->getTimestamp();

        try {
            $claims = JWT::decode($jwt, new Key(User::jwtSecret(), 'HS256'));
        } catch (Throwable) {
            throw new InvalidLinkTicketException;
        } finally {
            JWT::$timestamp = null;
        }

        if (($claims->purpose ?? null) !== self::PURPOSE
            || ! is_string($claims->sub ?? null)
            || ! is_string($claims->jti ?? null)
            || Cache::has(self::usedKey($claims->jti))) {
            throw new InvalidLinkTicketException;
        }

        $user = User::query()->find($claims->sub);
        $stored = Cache::get(self::accountKey($claims->jti));

        if ($user === null || ! is_array($stored)) {
            throw new InvalidLinkTicketException;
        }

        return [
            'user' => $user,
            'account' => new ProviderUser(
                provider: (string) $stored['provider'],
                id: (string) $stored['provider_user_id'],
                email: (string) $stored['provider_email'],
                emailVerified: true,
                name: (string) $stored['provider_name'],
            ),
            'jti' => $claims->jti,
        ];
    }

    /**
     * Burn the ticket. Returns false when it was already used (a concurrent
     * request won).
     */
    public static function markUsed(string $jti): bool
    {
        return Cache::add(self::usedKey($jti), true, now()->addMinutes(self::TTL_MINUTES + 1));
    }

    private static function accountKey(string $jti): string
    {
        return 'link-ticket-account:'.$jti;
    }

    private static function usedKey(string $jti): string
    {
        return 'link-ticket-used:'.$jti;
    }
}
