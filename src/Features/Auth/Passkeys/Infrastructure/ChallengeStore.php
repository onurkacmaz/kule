<?php

namespace Features\Auth\Passkeys\Infrastructure;

use Features\Auth\Shared\Support\SingleUse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Keeps WebAuthn challenges between the options call and the answer. The
 * API is stateless, so the client carries an opaque `challenge_id` back
 * instead of a session. Each challenge can be used once.
 */
final class ChallengeStore
{
    public const string REGISTRATION = 'registration';

    public const string ASSERTION = 'assertion';

    /**
     * @return string the challenge id
     */
    public static function put(string $type, string $challenge, ?string $userId): string
    {
        $id = Str::random(40);

        Cache::put(self::key($id), [
            'type' => $type,
            'challenge' => base64_encode($challenge),
            'user_id' => $userId,
        ], now()->addMinutes((int) config('webauthn.challenge_ttl', 5)));

        return $id;
    }

    /**
     * Take the challenge out of the store, if it exists and is of this type.
     *
     * @return array{challenge: string, user_id: ?string}|null
     */
    public static function pull(string $challengeId, string $type): ?array
    {
        $stored = SingleUse::take(self::key($challengeId));

        if (! is_array($stored) || ($stored['type'] ?? null) !== $type) {
            return null;
        }

        return [
            'challenge' => (string) base64_decode((string) $stored['challenge'], true),
            'user_id' => $stored['user_id'] ?? null,
        ];
    }

    private static function key(string $challengeId): string
    {
        return 'webauthn:'.hash('sha256', $challengeId);
    }
}
