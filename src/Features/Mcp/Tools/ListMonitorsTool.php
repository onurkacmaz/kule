<?php

namespace Features\Mcp\Tools;

use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
final class ListMonitorsTool extends KuleReadTool
{
    protected string $name = 'list_monitors';

    protected string $title = 'List monitors';

    protected string $description = 'List monitors by name, status, type, tag, pause state, or upcoming certificate or domain expiration.';

    protected string $permission = 'monitors.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->nullable()->max(255)->description('Search monitor names.'),
            'status' => $schema->string()->enum(MonitorStatus::class),
            'type' => $schema->string()->enum(MonitorType::class),
            'paused' => $schema->boolean()->description('Filter by whether monitoring is paused.'),
            'tag' => $schema->string()->max(30)->description('Filter by monitor tag.'),
            'expiring_within' => $schema->integer()->min(1)->max(120)->description('Include already expired monitors or those expiring within this many days.'),
            ...$this->pagination($schema),
        ];
    }
}
