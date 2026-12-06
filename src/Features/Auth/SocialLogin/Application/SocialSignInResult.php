<?php

namespace Features\Auth\SocialLogin\Application;

use App\Models\User;

/**
 * What a social sign-in ended with.
 */
final readonly class SocialSignInResult
{
    public const string AUTHENTICATED = 'authenticated';

    public const string TWO_FACTOR_REQUIRED = 'two_factor_required';

    public const string LINK_REQUIRED = 'link_required';

    public const string CONNECTED = 'connected';

    /**
     * @param  string|null  $token  API token (authenticated), challenge JWT (two_factor_required) or link ticket (link_required).
     * @param  list<string>  $methods  Proofs the user can give to link (link_required).
     */
    private function __construct(
        public string $result,
        public User $user,
        public ?string $token = null,
        public bool $newUser = false,
        public array $methods = [],
    ) {}

    public static function authenticated(User $user, string $token, bool $newUser = false): self
    {
        return new self(self::AUTHENTICATED, $user, $token, $newUser);
    }

    public static function twoFactorRequired(User $user, string $challenge): self
    {
        return new self(self::TWO_FACTOR_REQUIRED, $user, $challenge);
    }

    /**
     * @param  list<string>  $methods
     */
    public static function linkRequired(User $user, string $ticket, array $methods): self
    {
        return new self(self::LINK_REQUIRED, $user, $ticket, methods: $methods);
    }

    public static function connected(User $user): self
    {
        return new self(self::CONNECTED, $user);
    }
}
