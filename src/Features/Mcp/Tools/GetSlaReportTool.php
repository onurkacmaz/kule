<?php

namespace Features\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
final class GetSlaReportTool extends KuleReadTool
{
    protected string $name = 'get_sla_report';

    protected string $title = 'Get monthly SLA report';

    protected string $description = 'Report monthly uptime, incidents, downtime and whether each monitor met its SLO. The month is in the organization time zone.';

    protected string $permission = 'reports.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'month' => $schema->string()->pattern('^[0-9]{4}-(0[1-9]|1[0-2])$')->description('The month as YYYY-MM. Defaults to the current month.'),
            ...$this->pagination($schema),
        ];
    }
}
