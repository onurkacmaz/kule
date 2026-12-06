<?php

namespace Features\Auth\SocialLogin\Infrastructure;

/**
 * The configured social sign-in providers. A provider without a client id
 * or secret is disabled.
 */
class SocialProviders
{
    /** @var array<string, class-string<OAuthProvider>> */
    private const array CLASSES = [
        'google' => GoogleProvider::class,
        'github' => GithubProvider::class,
    ];

    /**
     * @return list<string>
     */
    public function enabled(): array
    {
        return array_values(array_filter(array_keys(self::CLASSES), fn (string $name) => $this->isEnabled($name)));
    }

    public function isEnabled(string $provider): bool
    {
        return isset(self::CLASSES[$provider])
            && filled(config("social.providers.{$provider}.client_id"))
            && filled(config("social.providers.{$provider}.client_secret"));
    }

    public function authorizeUrl(string $provider, string $redirectUri, string $state, string $codeChallenge): string
    {
        return $this->provider($provider)->authorizeUrl($redirectUri, $state, $codeChallenge);
    }

    /**
     * @throws SocialProviderException
     */
    public function userFromCode(string $provider, string $code, string $redirectUri, string $codeVerifier): ProviderUser
    {
        return $this->provider($provider)->userFromCode($code, $redirectUri, $codeVerifier);
    }

    /**
     * The provider's name as people know it.
     */
    public static function label(string $provider): string
    {
        return match ($provider) {
            'github' => 'GitHub',
            'google' => 'Google',
            default => ucfirst($provider),
        };
    }

    public function isAllowedRedirectUri(string $redirectUri): bool
    {
        return in_array($redirectUri, (array) config('social.redirect_uris', []), true);
    }

    private function provider(string $provider): OAuthProvider
    {
        if (! $this->isEnabled($provider)) {
            throw new SocialProviderException("The provider [{$provider}] is not enabled.");
        }

        $class = self::CLASSES[$provider];

        return new $class(
            (string) config("social.providers.{$provider}.client_id"),
            (string) config("social.providers.{$provider}.client_secret"),
        );
    }
}
