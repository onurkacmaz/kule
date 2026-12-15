<?php

namespace Features\Mcp\Auth\Passport;

use App\Models\Organization;
use App\Models\User;
use Closure;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Subscription\Shared\Support\McpEligibility;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use LogicException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

/**
 * Request-scoped bridge between Passport callbacks and Kule's consent record.
 */
final class McpPassportLifecycle
{
    public const string SCOPE = 'mcp:use';

    private ?string $stage = null;

    private ?McpConnection $connection = null;

    private ?string $clientId = null;

    private bool $persisted = false;

    public function __construct(private readonly McpEligibility $eligibility, private readonly ClientRepository $clients) {}

    /** @param Closure(): ResponseInterface $complete */
    public function completeConsent(McpConnection $connection, Closure $complete): ResponseInterface
    {
        return $this->within('consent', function () use ($connection, $complete): ResponseInterface {
            $this->connection = $this->lockConnection($connection->id);

            return $complete();
        });
    }

    /** @param Closure(): ResponseInterface $exchange */
    public function exchange(ServerRequestInterface $request, Closure $exchange): ResponseInterface
    {
        $body = $request->getParsedBody();
        $grant = is_array($body) ? ($body['grant_type'] ?? null) : null;
        if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
            throw OAuthServerException::unsupportedGrantType();
        }
        if (is_array($body) && array_key_exists('scope', $body) && $body['scope'] !== self::SCOPE) {
            throw OAuthServerException::invalidScope(self::SCOPE);
        }

        return $this->within($grant, $exchange);
    }

    /** The caller must first authenticate the presented bearer with Passport's ResourceServer. */
    public function resolve(User $actor, Token $token): McpConnection
    {
        abort_unless(! $actor->trashed() && $actor->id === $token->user_id && ! $token->revoked
            && $token->expires_at?->isFuture() && $token->scopes === [self::SCOPE], 401);

        $binding = $this->accessBinding($token->getKey());
        abort_if($binding === null || $binding->client_id !== $token->client_id
            || $this->clients->findActive($binding->client_id) === null, 401);
        $connection = McpConnection::query()->find($binding->connection_id);
        abort_if($connection === null || $connection->authorization_transaction_id === null
            || $connection->revoked_at !== null || $connection->user_id !== $actor->id, 401);
        abort_unless($this->organizationAllows($connection, $actor), 403);

        return $connection;
    }

    /** @param list<ScopeEntityInterface> $scopes */
    public function shouldBind(array $scopes): bool
    {
        return $this->stage !== null || in_array(self::SCOPE, $this->scopeNames($scopes), true);
    }

    /** @param list<ScopeEntityInterface> $scopes */
    public function verifyConsent(?string $userId, string $clientId, array $scopes): void
    {
        $this->requireScope($scopes);
        $connection = $this->connection;
        if ($this->stage !== 'consent' || $this->persisted || $connection === null || $connection->user_id !== $userId) {
            throw OAuthServerException::invalidGrant('Kule consent is missing or invalid.');
        }

        if ($connection->oauth_client_id !== $clientId
            && $this->clients->findActive($connection->oauth_client_id)?->getKey() !== $clientId) {
            throw OAuthServerException::invalidGrant('Kule consent belongs to a different OAuth client.');
        }
    }

    public function bindAuthCode(string $codeId, string $clientId): void
    {
        $connection = $this->connection ?? throw OAuthServerException::invalidGrant('Kule consent is missing.');
        DB::table('mcp_passport_auth_codes')->insert([
            'code_id' => $codeId,
            'connection_id' => $connection->id,
            'client_id' => $clientId,
        ]);
        $this->persisted = true;
    }

    public function lockAuthCodeBinding(string $codeId): bool
    {
        if ($this->stage !== 'authorization_code') {
            return false;
        }
        $binding = DB::table('mcp_passport_auth_codes')->where('code_id', $codeId)->first();
        if ($binding === null) {
            throw OAuthServerException::invalidGrant('Authorization code is missing its Kule connection.');
        }

        $this->setSource($binding);

        return true;
    }

    public function lockRefreshBinding(string $refreshTokenId): bool
    {
        if ($this->stage !== 'refresh_token') {
            return false;
        }

        $refresh = Passport::refreshToken()->newQuery()->find($refreshTokenId);
        $binding = $refresh === null ? null : $this->accessBinding($refresh->access_token_id);
        if ($binding === null) {
            throw OAuthServerException::invalidGrant('Refresh token is missing its Kule connection.');
        }

        $this->setSource($binding);

        $token = Passport::token()->newQuery()->lockForUpdate()->find($refresh->access_token_id);
        if ($token === null || $token->revoked || $token->client_id !== $binding->client_id
            || $token->user_id !== $this->connection?->user_id || $token->scopes !== [self::SCOPE]) {
            throw OAuthServerException::invalidGrant('Refresh token belongs to an inactive access token.');
        }

        return true;
    }

    /** @param list<ScopeEntityInterface> $scopes */
    public function verifyAccess(?string $userId, string $clientId, array $scopes): void
    {
        $this->requireScope($scopes);

        if (! in_array($this->stage, ['authorization_code', 'refresh_token'], true) || $this->persisted
            || $this->connection?->user_id !== $userId || $this->clientId !== $clientId) {
            throw OAuthServerException::invalidGrant('Access token is missing its Kule connection.');
        }
    }

    public function bindAccess(string $tokenId): void
    {
        $connection = $this->connection ?? throw OAuthServerException::invalidGrant('Access token is missing its Kule connection.');
        DB::table('mcp_passport_access_tokens')->insert([
            'token_id' => $tokenId,
            'connection_id' => $connection->id,
            'client_id' => $this->clientId,
        ]);
        $this->persisted = true;
    }

    /** @param Closure(): ResponseInterface $callback */
    private function within(string $stage, Closure $callback): ResponseInterface
    {
        if ($this->stage !== null) {
            throw new LogicException('An MCP OAuth operation is already active.');
        }

        if (Passport::token()->getConnection()->getName() !== DB::connection()->getName()) {
            throw new LogicException('Passport and MCP bindings must share a database connection.');
        }

        $this->stage = $stage;

        try {
            return DB::transaction(function () use ($callback): ResponseInterface {
                $response = $callback();
                if (! $this->persisted || $response->getStatusCode() >= 400) {
                    throw OAuthServerException::invalidGrant('Passport did not persist a bound credential.');
                }

                return $response;
            });
        } finally {
            $this->stage = null;
            $this->connection = null;
            $this->clientId = null;
            $this->persisted = false;
        }
    }

    private function setSource(stdClass $binding): void
    {
        if ($this->connection !== null) {
            throw OAuthServerException::invalidGrant('Multiple source credentials were presented.');
        }

        $this->connection = $this->lockConnection($binding->connection_id);
        $this->clientId = $binding->client_id;
    }

    private function lockConnection(string $id): McpConnection
    {
        $connection = McpConnection::query()->lockForUpdate()->find($id);
        if ($connection === null || $connection->authorization_transaction_id === null || $connection->revoked_at !== null) {
            throw OAuthServerException::invalidGrant('The Kule connection is inactive.');
        }

        $actor = User::query()->find($connection->user_id);
        if ($actor === null || ! $this->organizationAllows($connection, $actor)) {
            throw OAuthServerException::invalidGrant('Kule access is unavailable for this organization.');
        }

        return $connection;
    }

    private function organizationAllows(McpConnection $connection, User $actor): bool
    {
        $organization = Organization::query()->find($connection->organization_id);

        return $organization !== null && ($organization->isOwner($actor) || $organization->hasUser($actor))
            && $this->eligibility->allows($organization);
    }

    private function accessBinding(string $tokenId): ?stdClass
    {
        return DB::table('mcp_passport_access_tokens')->where('token_id', $tokenId)->first();
    }

    /** @param list<ScopeEntityInterface> $scopes */
    private function requireScope(array $scopes): void
    {
        if ($this->scopeNames($scopes) !== [self::SCOPE]) {
            throw OAuthServerException::invalidScope(self::SCOPE);
        }
    }

    /**
     * @param  list<ScopeEntityInterface>  $scopes
     * @return list<string>
     */
    private function scopeNames(array $scopes): array
    {
        return array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes);
    }
}
