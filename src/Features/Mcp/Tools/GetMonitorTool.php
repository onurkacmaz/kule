<?php

namespace Features\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
final class GetMonitorTool extends KuleReadTool
{
    protected string $name = 'get_monitor';

    protected string $title = 'Get monitor';

    protected string $description = 'Get monitor status, check settings, uptime statistics for 24 hours, 7 days and 30 days, and optional SLO metrics.';

    protected string $permission = 'monitors.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'monitor_id' => $schema->string()->format('uuid')->required()->description('Monitor identifier from list_monitors.'),
        ];
    }
}
