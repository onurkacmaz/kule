<?php

namespace Features\Mcp\Connections\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Infrastructure\RateLimiting\RateLimiter;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final readonly class AuthorizeToolCall
{
    public function __construct(
        private AuthorizeConnection $authorize,
        private RateLimiter $rateLimiter,
    ) {}

    public function __invoke(User $actor, string $connectionId, ?string $permission = null): Organization
    {
        $organization = ($this->authorize)($actor, $connectionId, $permission);
        $limits = TenantContext::runAs($organization, $this->rateLimiter->getPlanRateLimit(...));

        if ($this->rateLimiter->isUnlimited($limits)) {
            return $organization;
        }

        // Share the counter across tools and connections for this user and organization.
        $key = "rate-limit:{$organization->id}:{$actor->id}:mcp";

        if ($this->rateLimiter->tooManyAttempts($key, $limits)) {
            throw new TooManyRequestsHttpException($this->rateLimiter->availableIn($key));
        }

        $this->rateLimiter->hit($key, $limits);

        return $organization;
    }

    public function recordUse(User $actor, string $connectionId): void
    {
        rescue(fn () => McpConnection::query()
            ->whereKey($connectionId)
            ->where('user_id', $actor->id)
            ->whereNull('revoked_at')
            ->update(['last_used_at' => now()]));
    }
}
