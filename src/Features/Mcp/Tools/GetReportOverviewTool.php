<?php

namespace Features\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
final class GetReportOverviewTool extends KuleReadTool
{
    protected string $name = 'get_report_overview';

    protected string $title = 'Get reliability report';

    protected string $description = 'Summarize availability, response times and incidents with an optional previous-period comparison. Dates use the organization time zone.';

    protected string $permission = 'reports.read';

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->format('date')->description('First calendar day, inclusive. Defaults to 29 days before the end.'),
            'to' => $schema->string()->format('date')->description('Last calendar day, inclusive. Defaults to today. A report covers at most 366 days.'),
            'tag' => $schema->string()->nullable()->max(50)->description('Limit the report to monitors with this tag.'),
            'monitor' => $schema->string()->nullable()->format('uuid')->description('Limit the report to this monitor, taking precedence over tag.'),
            'compare' => $schema->boolean()->default(true)->description('Include totals for the preceding period.'),
            ...$this->pagination($schema),
        ];
    }
}
