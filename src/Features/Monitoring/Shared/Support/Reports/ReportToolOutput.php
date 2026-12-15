<?php

namespace Features\Monitoring\Shared\Support\Reports;

use Illuminate\Support\Arr;

final class ReportToolOutput
{
    private const array MONITOR_FIELDS = [
        'monitor_id', 'name', 'uptime_percentage', 'checks', 'failed_checks',
        'avg_response_time_ms', 'p95_ms', 'incidents', 'downtime_seconds',
        'mtta_seconds', 'mttr_seconds', 'slo_target', 'slo_met',
    ];

    private const array OVERVIEW_TOTAL_FIELDS = [
        'monitors', 'checks', 'uptime_percentage', 'incidents', 'downtime_seconds',
        'mtta_seconds', 'mttr_seconds', 'acknowledged_percentage', 'p95_ms',
    ];

    /**
     * Keep organization-wide totals across pages and omit configuration data
     * such as full monitor URLs, which can contain credentials or tokens.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function overview(array $report, int $page = 1, int $perPage = 25): array
    {
        return [
            'range' => Arr::only($report['range'], ['from', 'to', 'days', 'timezone', 'retention_days', 'data_from']),
            'previous' => $report['previous'] === null ? null : Arr::only($report['previous'], ['from', 'to']),
            'totals' => Arr::only($report['totals'], self::OVERVIEW_TOTAL_FIELDS),
            'previous_totals' => $report['previous_totals'] === null ? null : Arr::only($report['previous_totals'], self::OVERVIEW_TOTAL_FIELDS),
            ...self::monitorPage($report['monitors'], $page, $perPage),
        ];
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function sla(array $report, int $page = 1, int $perPage = 25): array
    {
        return [
            ...Arr::only($report, ['month', 'timezone', 'from', 'to']),
            'totals' => Arr::only($report['totals'], ['monitors', 'uptime_percentage', 'incidents', 'downtime_seconds']),
            ...self::monitorPage($report['monitors'], $page, $perPage),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $monitors
     * @return array{monitors: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, next_page: int|null}}
     */
    private static function monitorPage(array $monitors, int $page, int $perPage): array
    {
        $page = max(1, $page);
        $perPage = max(1, min($perPage, 100));
        $total = count($monitors);
        $lastPage = (int) ceil($total / $perPage);
        $rows = $page > $lastPage ? [] : array_slice($monitors, ($page - 1) * $perPage, $perPage);

        return [
            'monitors' => array_map(fn (array $row) => Arr::only($row, self::MONITOR_FIELDS), $rows),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'next_page' => $page < $lastPage ? $page + 1 : null,
            ],
        ];
    }
}
