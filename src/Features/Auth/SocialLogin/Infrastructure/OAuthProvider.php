<?php

namespace Features\Auth\SocialLogin\Infrastructure;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * An OAuth 2 authorization-code provider with PKCE (S256), without a session:
 * `state` and the verifier are kept by PkceState.
 */
abstract class OAuthProvider
{
    public function __construct(
        protected readonly string $clientId,
        protected readonly string $clientSecret,
    ) {}

    abstract public function name(): string;

    abstract protected function authorizeEndpoint(): string;

    abstract protected function scopes(): string;

    abstract public function userFromCode(string $code, string $redirectUri, string $codeVerifier): ProviderUser;

    public function authorizeUrl(string $redirectUri, string $state, string $codeChallenge): string
    {
        return $this->authorizeEndpoint().'?'.http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $this->scopes(),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            ...$this->extraAuthorizeParameters(),
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * @return array<string, string>
     */
    protected function extraAuthorizeParameters(): array
    {
        return [];
    }

    protected function http(): PendingRequest
    {
        return Http::acceptJson()->timeout(10)->connectTimeout(5);
    }

    /**
     * POST the code to the token endpoint and return the access token.
     */
    protected function exchange(string $url, string $code, string $redirectUri, string $codeVerifier): string
    {
        $response = $this->http()->asForm()->post($url, [
            'grant_type' => 'authorization_code',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ]);

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            throw new SocialProviderException($this->name().' refused the authorization code.');
        }

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getJson(string $url, string $token): array
    {
        $response = $this->http()->withToken($token)->get($url);

        return $this->json($response);
    }

    /**
     * @return array<int|string, mixed>
     */
    protected function json(Response $response): array
    {
        $data = $response->successful() ? $response->json() : null;

        if (! is_array($data)) {
            throw new SocialProviderException($this->name().' did not return the account.');
        }

        return $data;
    }
}
