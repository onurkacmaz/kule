<?php

namespace Features\Mcp\Resources;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\GetReportOverview\Application\GetReportOverviewHandler;
use Features\Monitoring\Shared\Support\Reports\ReportToolOutput;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;

final class ReportsSummaryResource extends KuleResource
{
    protected string $name = 'reports-summary';

    protected string $title = 'Last 30 days report summary';

    protected string $description = 'Availability, downtime, incidents, MTTA/MTTR, causes, noisiest monitors and responders for the last 30 days compared with the preceding period.';

    protected string $uri = 'kule://reports/summary';

    protected ?string $permission = 'reports.read';

    public function __construct(private readonly GetReportOverviewHandler $handler) {}

    protected function data(Organization $organization, User $actor, string $connectionId, Request $request): array
    {
        $report = ($this->handler)(organization: $organization, compare: true);
        $overview = ReportToolOutput::overview($report, 1, 10);

        $responders = array_map(
            fn (array $responder): array => Arr::only($responder, ['name', 'acknowledged', 'after_hours', 'mtta_seconds']),
            $report['responders'],
        );

        return [
            ...$overview,
            'causes' => $report['causes'],
            'noisiest' => $report['noisiest'],
            'responders' => $responders,
        ];
    }
}
