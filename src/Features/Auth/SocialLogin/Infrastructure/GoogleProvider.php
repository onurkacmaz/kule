<?php

namespace Features\Auth\SocialLogin\Infrastructure;

class GoogleProvider extends OAuthProvider
{
    public function name(): string
    {
        return 'google';
    }

    protected function authorizeEndpoint(): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth';
    }

    protected function scopes(): string
    {
        return 'openid email profile';
    }

    /**
     * Let people pick the account instead of silently using the last one.
     */
    protected function extraAuthorizeParameters(): array
    {
        return ['prompt' => 'select_account'];
    }

    public function userFromCode(string $code, string $redirectUri, string $codeVerifier): ProviderUser
    {
        $token = $this->exchange('https://oauth2.googleapis.com/token', $code, $redirectUri, $codeVerifier);
        $user = $this->getJson('https://openidconnect.googleapis.com/v1/userinfo', $token);

        if (! is_string($user['sub'] ?? null) || ! is_string($user['email'] ?? null)) {
            throw new SocialProviderException('Google did not return an e-mail address.');
        }

        return new ProviderUser(
            provider: 'google',
            id: $user['sub'],
            email: $user['email'],
            emailVerified: ($user['email_verified'] ?? false) === true,
            name: is_string($user['name'] ?? null) && $user['name'] !== '' ? $user['name'] : $user['email'],
        );
    }
}
