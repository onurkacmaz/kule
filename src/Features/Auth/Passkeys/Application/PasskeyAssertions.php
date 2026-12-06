<?php

namespace Features\Auth\Passkeys\Application;

use App\Models\User;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Auth\Passkeys\Infrastructure\ChallengeStore;
use Features\Auth\Passkeys\Infrastructure\InvalidPasskeyException;
use Features\Auth\Passkeys\Infrastructure\WebAuthnServer;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;

/**
 * Turns a browser's passkey answer into the user it proves, for signing in
 * and as an identity proof.
 */
class PasskeyAssertions
{
    public function __construct(
        private readonly WebAuthnServer $server,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  User|null  $expected  when given, the passkey must belong to this user
     * @param  array<string, mixed>  $credential  PublicKeyCredential.toJSON() of a sign-in
     *
     * @throws InvalidPasskeyException
     */
    public function verifyFor(?User $expected, string $challengeId, array $credential): User
    {
        $challenge = ChallengeStore::pull($challengeId, ChallengeStore::ASSERTION);

        if ($challenge === null) {
            throw new InvalidPasskeyException('Unknown, used or expired challenge.');
        }

        $credentialId = WebAuthnServer::credentialId($credential);
        $passkey = $credentialId === null ? null : Passkey::query()->with('user')->where('credential_id', $credentialId)->first();

        if ($passkey === null || $passkey->user === null) {
            throw new InvalidPasskeyException('Unknown passkey.');
        }

        // Someone else's passkey never proves this account, whatever the signature says.
        if ($expected !== null && $passkey->user_id !== $expected->id) {
            throw new InvalidPasskeyException('The passkey belongs to another user.');
        }

        if ($challenge['user_id'] !== null && $passkey->user_id !== $challenge['user_id']) {
            throw new InvalidPasskeyException('The challenge was issued for another user.');
        }

        $counter = $this->server->verifyAssertion($credential, $challenge['challenge'], $passkey);

        // A counter that does not move forward means the key may have been cloned.
        // Authenticators that never count (always 0) are fine.
        if ($passkey->sign_count > 0 && $counter <= $passkey->sign_count) {
            $this->audit->action('auth.passkey.counter_mismatch', $passkey, [
                'stored' => $passkey->sign_count,
                'received' => $counter,
            ]);

            throw new InvalidPasskeyException('The passkey sign counter did not increase.');
        }

        $passkey->forceFill(['sign_count' => $counter, 'last_used_at' => now()])->save();

        return $passkey->user;
    }
}
