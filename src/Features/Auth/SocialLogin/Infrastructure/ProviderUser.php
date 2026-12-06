<?php

namespace Features\Auth\SocialLogin\Infrastructure;

use App\Models\User;

/**
 * The account a provider vouched for.
 */
final readonly class ProviderUser
{
    public string $email;

    public function __construct(
        public string $provider,
        public string $id,
        string $email,
        public bool $emailVerified,
        public string $name,
    ) {
        $this->email = User::normalizeEmail($email);
    }
}
