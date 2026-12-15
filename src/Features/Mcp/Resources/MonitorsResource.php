<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Monitors\Application\ReadMonitors;
use Features\Monitoring\GetMonitors\Application\GetMonitors;
use Features\Monitoring\GetMonitors\Application\GetMonitorsHandler;
use Laravel\Mcp\Request;

final class MonitorsResource extends KuleResource
{
    protected string $name = 'monitors';

    protected string $title = 'Monitors';

    protected string $description = 'The organization monitors with safe configuration fields. Target URLs and secrets are omitted.';

    protected string $uri = 'kule://monitors';

    protected ?string $permission = 'monitors.read';

    public function __construct(private readonly GetMonitorsHandler $handler) {}

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $monitors = ($this->handler)(new GetMonitors(
            organization: $organization,
            search: null,
            status: null,
            type: null,
            paused: null,
            tag: null,
            expiringWithin: null,
            page: 1,
            perPage: 100,
            searchTargets: false,
        ));

        return [
            'monitors' => array_map(ReadMonitors::present(...), $monitors->items()),
            'pagination' => [
                'page' => 1,
                'per_page' => 100,
                'total' => $monitors->total(),
                'next_page' => $monitors->hasMorePages() ? 2 : null,
            ],
        ];
    }
}
