<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Laravel\Mcp\Request;

final class OrganizationResource extends KuleResource
{
    protected string $name = 'organization';

    protected string $title = 'Organization';

    protected string $description = 'The organization attached to this connection: id, name, slug, description and membership counts.';

    protected string $uri = 'kule://organization';

    protected ?string $permission = 'organization.read';

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $result = $this->operation('get_current_organization', $organization, $actor);

        return is_array($result['data'] ?? null) ? $result['data'] : [];
    }
}
