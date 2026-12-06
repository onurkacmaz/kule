<?php

namespace Tests\Support;

use Features\Auth\SocialLogin\Infrastructure\ProviderUser;
use Features\Auth\SocialLogin\Infrastructure\SocialProviderException;
use Features\Auth\SocialLogin\Infrastructure\SocialProviders;

/**
 * Google and GitHub without the network: the next code exchange returns the
 * account given to willReturn().
 */
class FakeSocialProviders extends SocialProviders
{
    public ?ProviderUser $next = null;

    /** @var list<array{provider: string, code: string, redirect_uri: string, verifier: string}> */
    public array $exchanges = [];

    public function willReturn(string $provider, string $id, string $email, bool $verified = true, string $name = 'Ayşe Demir'): self
    {
        $this->next = new ProviderUser($provider, $id, $email, $verified, $name);

        return $this;
    }

    public function isEnabled(string $provider): bool
    {
        return in_array($provider, ['google', 'github'], true);
    }

    public function authorizeUrl(string $provider, string $redirectUri, string $state, string $codeChallenge): string
    {
        return "https://{$provider}.test/authorize?".http_build_query(['state' => $state, 'code_challenge' => $codeChallenge]);
    }

    public function userFromCode(string $provider, string $code, string $redirectUri, string $codeVerifier): ProviderUser
    {
        $this->exchanges[] = ['provider' => $provider, 'code' => $code, 'redirect_uri' => $redirectUri, 'verifier' => $codeVerifier];

        if ($this->next === null || $code === 'refused') {
            throw new SocialProviderException("{$provider} refused the authorization code.");
        }

        return $this->next;
    }
}
