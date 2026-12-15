<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Features\Mcp\Monitors\Application\ReadMonitors;
use Features\Monitoring\GetMonitor\Application\GetMonitor;
use Features\Monitoring\GetMonitor\Application\GetMonitorHandler;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Support\UriTemplate;

final class MonitorResource extends KuleResource implements HasUriTemplate
{
    protected string $name = 'monitor';

    protected string $title = 'Monitor';

    protected string $description = 'One organization monitor with safe configuration fields and its uptime, response time and SLO statistics.';

    protected ?string $permission = 'monitors.read';

    public function __construct(private readonly GetMonitorHandler $handler) {}

    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('kule://monitors/{monitor_id}');
    }

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $monitorId = $request->get('monitor_id');
        abort_unless(is_string($monitorId) && Str::isUuid($monitorId), 422);

        [$monitor, $stats] = ($this->handler)(new GetMonitor($organization, $monitorId));

        return [...ReadMonitors::present($monitor), 'stats' => ReadMonitors::stats($stats)];
    }
}
