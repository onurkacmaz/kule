<?php

namespace Features\Monitoring\GetSlaReport\Application;

use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\SloCalculator;
use Features\Monitoring\Shared\Support\UptimeCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Group('Reports')]
class GetSlaReportController
{
    /**
     * Monthly availability report.
     *
     * For each monitor that existed during `month` (`YYYY-MM`, the current
     * month by default, in the organization's timezone): uptime from the
     * checks, downtime and incidents, mean time to recovery and whether the
     * SLO target was met. `format=csv` downloads it as CSV. Months older than
     * the plan's check retention have no uptime figures.
     */
    public function __invoke(Request $request, UptimeCalculator $uptime, SloCalculator $slo): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'format' => ['sometimes', 'in:json,csv'],
        ]);

        $organization = TenantContext::getOrganization();
        $timezone = (new OrganizationPreferences($organization))->timezone();
        $start = CarbonImmutable::createFromFormat('Y-m-d H:i:s', ($data['month'] ?? now($timezone)->format('Y-m')).'-01 00:00:00', $timezone);
        $end = $start->endOfMonth();
        $to = $end->min(now());

        $monitors = Monitor::query()
            ->forOrganization($organization->id)
            ->withTrashed()
            ->where('created_at', '<=', $end)
            ->where(fn ($query) => $query->whereNull('deleted_at')->orWhere('deleted_at', '>=', $start))
            ->orderBy('name')
            ->get();

        $rows = $monitors->map(function (Monitor $monitor) use ($uptime, $slo, $start, $to) {
            $stats = $uptime->stats($monitor, $start->utc(), $to->utc());
            $incidents = Incident::query()->withoutOrganization()->where('monitor_id', $monitor->id)
                ->whereBetween('started_at', [$start->utc(), $to->utc()])->get(['started_at', 'resolved_at']);
            $resolved = $incidents->whereNotNull('resolved_at');
            $downtime = $slo->downtimeSeconds($monitor, $start->utc(), $to->utc());
            $target = $monitor->slo_target === null ? null : (float) $monitor->slo_target;
            $period = max(1, $start->diffInSeconds($to));

            return [
                'monitor_id' => $monitor->id,
                'name' => $monitor->name,
                'target' => $monitor->target(),
                'uptime_percentage' => $stats['uptime_percentage'],
                'checks' => $stats['checks'],
                'failed_checks' => $stats['failed'],
                'avg_response_time_ms' => $stats['avg_response_time_ms'],
                'incidents' => $incidents->count(),
                'downtime_seconds' => $downtime,
                'mttr_seconds' => $resolved->isEmpty() ? null : (int) round($resolved->avg(fn ($incident) => $incident->started_at->diffInSeconds($incident->resolved_at))),
                'slo_target' => $target,
                'slo_met' => $target === null ? null : (100 - $downtime / $period * 100) >= $target,
            ];
        })->values();

        $report = [
            'month' => $start->format('Y-m'),
            'timezone' => $timezone,
            'from' => $start->toIso8601String(),
            'to' => $to->toIso8601String(),
            'totals' => [
                'monitors' => $rows->count(),
                'incidents' => $rows->sum('incidents'),
                'downtime_seconds' => $rows->sum('downtime_seconds'),
                'uptime_percentage' => $rows->sum('checks') > 0
                    ? round(($rows->sum('checks') - $rows->sum('failed_checks')) / $rows->sum('checks') * 100, 3)
                    : null,
            ],
            'monitors' => $rows->all(),
        ];

        if (($data['format'] ?? 'json') === 'csv') {
            return response()->streamDownload(function () use ($report): void {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['monitor', 'target', 'uptime_percentage', 'checks', 'failed_checks', 'avg_response_time_ms', 'incidents', 'downtime_seconds', 'mttr_seconds', 'slo_target', 'slo_met']);
                foreach ($report['monitors'] as $row) {
                    fputcsv($out, [$row['name'], $row['target'], $row['uptime_percentage'], $row['checks'], $row['failed_checks'], $row['avg_response_time_ms'], $row['incidents'], $row['downtime_seconds'], $row['mttr_seconds'], $row['slo_target'], $row['slo_met'] === null ? '' : ($row['slo_met'] ? 'yes' : 'no')]);
                }
                fclose($out);
            }, "sla-{$report['month']}.csv", ['Content-Type' => 'text/csv; charset=utf-8']);
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Report fetched successfully'),
            'data' => $report,
        ]);
    }
}
