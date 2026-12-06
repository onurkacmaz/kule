<?php

namespace Features\Auth\Shared\Support;

use App\Models\User;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\Passkey;
use Features\Auth\Shared\Infrastructure\Eloquent\Models\SocialIdentity;
use Features\Compliance\Shared\Contracts\ExportsUserData;

/**
 * The user's passkeys and connected accounts in the GDPR export. Key
 * material (public keys, credential ids) stays out: it identifies nothing
 * for the person and is of no use outside this site.
 */
class SignInMethodsExporter implements ExportsUserData
{
    public function section(): string
    {
        return 'sign_in_methods';
    }

    public function export(User $user): array
    {
        return [
            'has_password' => $user->hasPassword(),
            'passkeys' => $user->passkeys()->oldest()->get()->map(fn (Passkey $passkey) => [
                'name' => $passkey->name,
                'created_at' => $passkey->created_at?->toIso8601String(),
                'last_used_at' => $passkey->last_used_at?->toIso8601String(),
            ])->all(),
            'providers' => $user->socialIdentities()->oldest()->get()->map(fn (SocialIdentity $identity) => [
                'provider' => $identity->provider,
                'email' => $identity->email,
                'connected_at' => $identity->created_at?->toIso8601String(),
            ])->all(),
        ];
    }
}
