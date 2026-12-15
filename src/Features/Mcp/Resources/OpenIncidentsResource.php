<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Laravel\Mcp\Request;

final class OpenIncidentsResource extends KuleResource
{
    protected string $name = 'open-incidents';

    protected string $title = 'Open incidents';

    protected string $description = 'Unresolved incidents for the organization, with monitor name, status, duration and acknowledgement fields.';

    protected string $uri = 'kule://incidents/open';

    protected ?string $permission = 'incidents.read';

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $result = $this->operation('list_incidents', $organization, $actor, [
            'status' => 'open',
            'per_page' => 100,
        ]);

        return [
            'incidents' => $result['data'] ?? [],
            'pagination' => $result['meta'] ?? [],
        ];
    }
}
