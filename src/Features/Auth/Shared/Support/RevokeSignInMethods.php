<?php

namespace Features\Auth\Shared\Support;

use App\Models\User;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Removes every way into an account. Used when the verified owner of an
 * address claims an account that was registered with it but never proven:
 * whoever registered it (possibly an attacker preparing a takeover) loses
 * access, whatever they set up.
 */
class RevokeSignInMethods
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    public function forTakeover(User $user, string $provider): void
    {
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->passkeys()->delete();
            $user->socialIdentities()->delete();

            $user->forceFill([
                'password' => null,
                'remember_token' => null,
                'two_factor_enabled' => false,
                'two_factor_verified' => false,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
            ])->save();

            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        });

        $this->audit->action('auth.social.takeover', $user, ['provider' => $provider]);
    }
}
