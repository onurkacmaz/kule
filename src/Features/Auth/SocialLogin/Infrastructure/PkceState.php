<?php

namespace Features\Auth\SocialLogin\Infrastructure;

use Features\Auth\Shared\Support\SingleUse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * OAuth `state` values and their PKCE verifiers, kept server-side because
 * this API has no session. Each state is bound to one provider, one redirect
 * URI and one intent, and can be used once.
 */
final class PkceState
{
    /**
     * @return array{state: string, challenge: string}
     */
    public static function issue(string $provider, string $redirectUri, string $intent, ?string $userId): array
    {
        $state = Str::random(40);
        $verifier = Str::random(64);

        Cache::put(self::key($state), [
            'provider' => $provider,
            'redirect_uri' => $redirectUri,
            'intent' => $intent,
            'user_id' => $userId,
            'verifier' => $verifier,
        ], now()->addMinutes(max(1, (int) config('social.state_ttl', 10))));

        return [
            'state' => $state,
            'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ];
    }

    /**
     * @return array{provider: string, redirect_uri: string, intent: string, user_id: ?string, verifier: string}|null
     */
    public static function pull(string $state): ?array
    {
        if ($state === '' || strlen($state) > 100) {
            return null;
        }

        $data = SingleUse::take(self::key($state));

        return is_array($data) ? $data : null;
    }

    private static function key(string $state): string
    {
        return 'oauth-state:'.hash('sha256', $state);
    }
}
