<?php

namespace Features\Monitoring\GetSlaReport\Application;

use Dedoc\Scramble\Attributes\Group;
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
    public function __invoke(Request $request, GetSlaReportHandler $handler): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'format' => ['sometimes', 'in:json,csv'],
        ]);

        $report = $handler(TenantContext::getOrganization(), $data['month'] ?? null);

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
