<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Laravel\Mcp\Request;

final class DashboardResource extends KuleResource
{
    protected string $name = 'dashboard';

    protected string $title = 'Dashboard health summary';

    protected string $description = 'Current monitor health counts for the organization, with paused monitors counted separately.';

    protected string $uri = 'kule://dashboard';

    protected ?string $permission = 'monitors.read';

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $result = $this->operation('get_dashboard_overview', $organization, $actor);

        return is_array($result['data'] ?? null) ? $result['data'] : [];
    }
}
