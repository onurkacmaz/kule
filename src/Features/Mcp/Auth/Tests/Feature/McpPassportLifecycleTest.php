<?php

use App\Models\Organization;
use Features\Mcp\Auth\Application\AuthorizeConsent;
use Features\Mcp\Auth\Passport\McpPassportLifecycle;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Bridge\User as PassportUser;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    static $keys;
    if ($keys === null) {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        $keys = ['passport.private_key' => $privateKey, 'passport.public_key' => openssl_pkey_get_details($key)['key']];
    }

    config(['billing.provider' => 'stripe', ...$keys]);
    Passport::tokensCan([McpPassportLifecycle::SCOPE => 'Use Kule MCP']);
    [$this->actor, $this->organization] = userInOrganization('owner');
    $this->plan = Plan::factory()->create(['features' => ['mcp-access']]);
    $this->pay = function ($organization): void {
        $subscription = Subscription::factory()->active()->create([
            'organization_id' => $organization->id,
            'plan_id' => $this->plan->id,
        ]);
        app(SubscriptionPaymentEvidence::class)->record(
            $organization, 'stripe', $subscription->stripe_id, 'inv-'.Str::uuid(), 1000
        );
    };
    ($this->pay)($this->organization);

    $this->redirectUri = 'https://assistant.example/callback';
    $this->client = Passport::client()->newQuery()->create([
        'name' => 'Test assistant',
        'redirect_uris' => [$this->redirectUri],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'revoked' => false,
    ]);
    $this->connection = app(AuthorizeConsent::class)->approve(
        $this->actor,
        $this->organization->id,
        (string) Str::uuid(),
        $this->client->id,
        $this->client->name,
        ['monitors.read']
    );

    $this->server = app(AuthorizationServer::class);
    $this->lifecycle = app(McpPassportLifecycle::class);
    $this->verifier = str_repeat('v', 64);
    $this->authorize = function () {
        $request = (new ServerRequest('GET', 'https://mcp.example/oauth/authorize'))->withQueryParams([
            'client_id' => $this->client->id,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => McpPassportLifecycle::SCOPE,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);

        $auth = $this->server->validateAuthorizationRequest($request);
        $auth->setUser(new PassportUser($this->actor->id));
        $auth->setAuthorizationApproved(true);

        return $auth;
    };
    $this->issueCode = function ($connection = null): string {
        $auth = ($this->authorize)();
        $response = $this->lifecycle->completeConsent($connection ?? $this->connection, fn () => $this->server->completeAuthorizationRequest($auth, new Response));
        parse_str((string) parse_url($response->getHeaderLine('Location'), PHP_URL_QUERY), $payload);

        return $payload['code'];
    };
    $this->exchange = function (array $payload): array {
        $request = (new ServerRequest('POST', 'https://mcp.example/oauth/token'))
            ->withParsedBody(['client_id' => $this->client->id, ...$payload]);

        $response = $this->lifecycle->exchange($request, fn () => $this->server->respondToAccessTokenRequest($request, new Response));

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    };
    $this->codeExchange = fn (string $code, ?string $verifier = null): array => ($this->exchange)([
        'grant_type' => 'authorization_code',
        'code' => $code,
        'code_verifier' => $verifier ?? $this->verifier,
        'redirect_uri' => $this->redirectUri,
    ]);
    $this->resolve = function (string $bearer) {
        $request = (new ServerRequest('POST', 'https://mcp.example/mcp'))->withHeader('Authorization', "Bearer {$bearer}");
        $authenticated = app(ResourceServer::class)->validateAuthenticatedRequest($request);
        $token = Passport::token()->newQuery()->findOrFail($authenticated->getAttribute('oauth_access_token_id'));

        return $this->lifecycle->resolve($this->actor, $token);
    };
});

it('binds authorization code, access and rotated refresh tokens to the same exact organization connection', function (): void {
    $code = ($this->issueCode)();
    $tokens = ($this->codeExchange)($code);
    expect(($this->resolve)($tokens['access_token'])->is($this->connection))->toBeTrue();
    expect(fn () => ($this->codeExchange)($code))->toThrow(OAuthServerException::class);

    $rotated = ($this->exchange)(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]);
    expect(($this->resolve)($rotated['access_token'])->is($this->connection))->toBeTrue();
    expect(fn () => ($this->exchange)(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]))
        ->toThrow(OAuthServerException::class);
    expect(fn () => ($this->resolve)($tokens['access_token']))->toThrow(OAuthServerException::class);

    $otherOrganization = Organization::factory()->create(['owner_id' => $this->actor->id]);
    ($this->pay)($otherOrganization);
    $otherConnection = app(AuthorizeConsent::class)->approve(
        $this->actor, $otherOrganization->id, (string) Str::uuid(), $this->client->id, $this->client->name, ['monitors.read']
    );
    $otherTokens = ($this->codeExchange)(($this->issueCode)($otherConnection));
    expect(($this->resolve)($otherTokens['access_token'])->is($otherConnection))->toBeTrue()
        ->and(($this->resolve)($rotated['access_token'])->is($this->connection))->toBeTrue();
});

it('requires consent before issuing an MCP code and fails closed for an unknown code binding', function (): void {
    $auth = ($this->authorize)();
    expect(fn () => $this->server->completeAuthorizationRequest($auth, new Response))->toThrow(OAuthServerException::class);
    expect(Passport::authCode()->newQuery()->count())->toBe(0);

    $code = ($this->issueCode)();
    DB::table('mcp_passport_auth_codes')->delete();
    expect(fn () => ($this->codeExchange)($code))->toThrow(OAuthServerException::class);
    expect(Passport::token()->newQuery()->count())->toBe(0);
});

it('does not spend a code when the PKCE verifier fails or lose the link when rotating', function (): void {
    $code = ($this->issueCode)();
    expect(fn () => ($this->codeExchange)($code, str_repeat('x', 64)))->toThrow(OAuthServerException::class);
    expect(Passport::token()->newQuery()->count())->toBe(0);
    $tokens = ($this->codeExchange)($code);
    expect(($this->resolve)($tokens['access_token'])->is($this->connection))->toBeTrue();

    expect(fn () => ($this->exchange)(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'scope' => '']))
        ->toThrow(OAuthServerException::class);
    expect(($this->resolve)($tokens['access_token'])->is($this->connection))->toBeTrue();
});

it('rejects access without a persisted binding and blocks refresh on a revoked connection', function (): void {
    $tokens = ($this->codeExchange)(($this->issueCode)());
    $this->connection->forceFill(['revoked_at' => now()])->save();
    expect(fn () => ($this->resolve)($tokens['access_token']))->toThrow(HttpException::class);
    expect(fn () => ($this->exchange)(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]))
        ->toThrow(OAuthServerException::class);

    $this->connection->forceFill(['revoked_at' => null])->save();
    DB::table('mcp_passport_access_tokens')->delete();
    expect(fn () => ($this->resolve)($tokens['access_token']))->toThrow(HttpException::class);
    expect(fn () => ($this->exchange)(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']]))
        ->toThrow(OAuthServerException::class);
});

it('rolls back Passport and the connection link together when an exchange fails after persistence', function (): void {
    $code = ($this->issueCode)();
    $request = (new ServerRequest('POST', 'https://mcp.example/oauth/token'))->withParsedBody([
        'grant_type' => 'authorization_code',
        'client_id' => $this->client->id,
        'code' => $code,
        'code_verifier' => $this->verifier,
        'redirect_uri' => $this->redirectUri,
    ]);

    expect(fn () => $this->lifecycle->exchange($request, function () use ($request): never {
        $this->server->respondToAccessTokenRequest($request, new Response);

        throw new RuntimeException('Response interrupted.');
    }))->toThrow(RuntimeException::class, 'Response interrupted.');
    expect(Passport::token()->newQuery()->count())->toBe(0)
        ->and(DB::table('mcp_passport_access_tokens')->count())->toBe(0)
        ->and(Passport::authCode()->newQuery()->where('revoked', false)->count())->toBe(1);

    $tokens = ($this->codeExchange)($code);
    expect(($this->resolve)($tokens['access_token'])->is($this->connection))->toBeTrue();
});
