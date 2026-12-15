<?php

namespace Features\Mcp\Operations;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\GetReportOverview\Application\GetReportOverviewHandler;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\PerformanceStats;
use Features\Monitoring\Shared\Support\Reports\ReportToolOutput;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final readonly class MonitorReportAnalysis
{
    public function __construct(
        private GetReportOverviewHandler $overview,
        private PerformanceStats $performance,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function worstPerforming(Organization $organization, User $actor, array $arguments): array
    {
        $data = $this->validate($arguments, ['sort_by' => ['sometimes', Rule::in(['uptime_percentage', 'p95_ms', 'downtime_seconds'])]]);
        $report = $this->report($organization, $data);
        $metric = $data['sort_by'] ?? 'uptime_percentage';
        $report['monitors'] = array_values(array_filter($report['monitors'], fn (array $monitor): bool => $monitor[$metric] !== null));

        usort($report['monitors'], function (array $first, array $second) use ($metric): int {
            $comparison = $first[$metric] <=> $second[$metric];

            if ($metric !== 'uptime_percentage') {
                $comparison = -$comparison;
            }

            return $comparison ?: ($first['monitor_id'] <=> $second['monitor_id']);
        });

        return ['data' => [
            'sort_by' => $metric,
            ...ReportToolOutput::overview($report, (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25)),
        ]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function downtime(Organization $organization, User $actor, array $arguments): array
    {
        return $this->worstPerforming($organization, $actor, [...$arguments, 'sort_by' => 'downtime_seconds']);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function performanceTrends(Organization $organization, User $actor, array $arguments): array
    {
        $data = $this->validate($arguments);
        $report = $this->report($organization, $data);
        $page = (int) ($data['page'] ?? 1);
        $perPage = (int) ($data['per_page'] ?? 25);
        $total = count($report['daily']);
        $lastPage = (int) ceil($total / $perPage);

        return ['data' => [
            'range' => $report['range'],
            'totals' => $report['totals'],
            'daily' => $page > $lastPage ? [] : array_slice($report['daily'], ($page - 1) * $perPage, $perPage),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'next_page' => $page < $lastPage ? $page + 1 : null,
            ],
        ]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function monitorPerformance(Organization $organization, User $actor, array $arguments): array
    {
        $data = Validator::make($arguments, [
            'monitor_id' => ['required', 'uuid'],
            'period' => ['sometimes', Rule::in(array_keys(PerformanceStats::PERIODS))],
        ])->validate();

        $monitor = Monitor::query()->forOrganization($organization->id)->findOrFail($data['monitor_id']);
        $performance = $this->performance->forMonitor($monitor, $data['period'] ?? '24h');

        foreach ($performance['buckets'] as $index => $bucket) {
            $regions = [];
            foreach ($bucket['regions'] as $region => $stats) {
                $regions[] = ['region' => $region, ...$stats];
            }
            $performance['buckets'][$index]['regions'] = $regions;
        }

        return ['data' => $performance];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function report(Organization $organization, array $data): array
    {
        return ($this->overview)(
            organization: $organization,
            from: $data['from'] ?? null,
            to: $data['to'] ?? null,
            tag: $data['tag'] ?? null,
            monitorId: $data['monitor'] ?? null,
            compare: false,
        );
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validate(array $arguments, array $rules = []): array
    {
        return Validator::make($arguments, [
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:50'],
            'monitor' => ['sometimes', 'nullable', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            ...$rules,
        ])->validate();
    }
}
