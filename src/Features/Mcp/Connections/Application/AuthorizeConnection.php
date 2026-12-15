<?php

namespace Features\Mcp\Connections\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Subscription\Shared\Support\McpEligibility;

final readonly class AuthorizeConnection
{
    public function __construct(private McpEligibility $eligibility) {}

    /**
     * The transport resolves the connection ID from a verified access token.
     * Neither the ID nor the actor may come from tool arguments. A null
     * permission allows capabilities available to any permissioned connection.
     */
    public function __invoke(User $actor, string $connectionId, ?string $permission = null): Organization
    {
        $connection = McpConnection::query()
            ->where('user_id', $actor->id)
            ->whereNull('revoked_at')
            ->find($connectionId);

        abort_if($connection === null || $actor->trashed(), 403);

        $organization = Organization::query()->find($connection->organization_id);

        abort_if($organization === null || (! $organization->isOwner($actor) && ! $organization->hasUser($actor)), 403);

        if ($permission === null) {
            abort_if($connection->permissions === [], 403);
        } else {
            abort_unless(in_array($permission, $connection->permissions, true), 403);
        }

        abort_unless($this->eligibility->allows($organization), 402);

        return $organization;
    }
}
