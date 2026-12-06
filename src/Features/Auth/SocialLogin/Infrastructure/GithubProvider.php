<?php

namespace Features\Auth\SocialLogin\Infrastructure;

class GithubProvider extends OAuthProvider
{
    public function name(): string
    {
        return 'github';
    }

    protected function authorizeEndpoint(): string
    {
        return 'https://github.com/login/oauth/authorize';
    }

    protected function scopes(): string
    {
        return 'read:user user:email';
    }

    /**
     * The address is the account's primary one, and it counts as verified
     * only when GitHub says so for that address. The public profile e-mail is
     * never used: it may be any address the person typed.
     */
    public function userFromCode(string $code, string $redirectUri, string $codeVerifier): ProviderUser
    {
        $token = $this->exchange('https://github.com/login/oauth/access_token', $code, $redirectUri, $codeVerifier);
        $user = $this->getJson('https://api.github.com/user', $token);
        $emails = $this->getJson('https://api.github.com/user/emails', $token);

        $primary = collect($emails)->first(fn ($email) => is_array($email) && ($email['primary'] ?? false) === true);

        if (! isset($user['id']) || ! is_array($primary) || ! is_string($primary['email'] ?? null)) {
            throw new SocialProviderException('GitHub did not return an e-mail address.');
        }

        $name = collect([$user['name'] ?? null, $user['login'] ?? null, $primary['email']])
            ->first(fn ($value) => is_string($value) && $value !== '');

        return new ProviderUser(
            provider: 'github',
            id: (string) $user['id'],
            email: $primary['email'],
            emailVerified: ($primary['verified'] ?? false) === true,
            name: $name,
        );
    }
}
