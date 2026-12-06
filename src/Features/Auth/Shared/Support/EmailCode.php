<?php

namespace Features\Auth\Shared\Support;

use App\Models\User;
use Features\Auth\Shared\Notifications\EmailCodeNotification;
use Illuminate\Support\Facades\Cache;

/**
 * Six-digit codes sent by e-mail to prove control of the account's address.
 * One code per user and purpose; it is single use and is burnt after
 * MAX_ATTEMPTS wrong guesses.
 */
final class EmailCode
{
    public const int MAX_ATTEMPTS = 5;

    public static function send(User $user, string $purpose): void
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $expiresAt = now()->addMinutes(self::ttl());

        Cache::put(self::key($user, $purpose), [
            'hash' => hash('sha256', $code),
            'attempts' => 0,
            'expires_at' => $expiresAt->getTimestamp(),
        ], $expiresAt);

        $user->notify(new EmailCodeNotification($code, self::ttl()));
    }

    public static function verify(User $user, string $purpose, string $code): bool
    {
        $key = self::key($user, $purpose);

        // One check at a time per code, so concurrent guesses cannot all read
        // the same attempt count, and a right code cannot be used twice.
        return SingleUse::exclusive($key, fn () => self::check($key, $code), busy: false);
    }

    private static function check(string $key, string $code): bool
    {
        $entry = Cache::get($key);

        if (! is_array($entry)) {
            return false;
        }

        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (hash_equals($entry['hash'], hash('sha256', $code))) {
            Cache::forget($key);

            return true;
        }

        $entry['attempts']++;

        if ($entry['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($key);
        } else {
            Cache::put($key, $entry, now()->setTimestamp($entry['expires_at']));
        }

        return false;
    }

    private static function key(User $user, string $purpose): string
    {
        return 'email-code:'.$purpose.':'.$user->getKey();
    }

    private static function ttl(): int
    {
        return max(1, (int) config('auth.confirmation.email_code_ttl', 10));
    }
}
