<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Connections\Application\ConnectionCapabilities;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Laravel\Mcp\Request;

final class CapabilitiesResource extends KuleResource
{
    protected string $name = 'capabilities';

    protected string $title = 'Connection capabilities';

    protected string $description = 'Permissions granted to this connection and the tools, resources and prompts it can use right now.';

    protected string $uri = 'kule://capabilities';

    protected ?string $permission = null;

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $connection = McpConnection::query()
            ->where('organization_id', $organization->id)
            ->where('user_id', $actor->id)
            ->whereNull('revoked_at')
            ->findOrFail($connectionId);

        return app(ConnectionCapabilities::class)($organization, $actor, $connection);
    }
}
