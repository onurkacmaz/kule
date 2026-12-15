<?php

namespace Features\Monitoring\GetReportOverview\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\Reports\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Reports')]
class GetReportOverviewController
{
    /**
     * Availability, response time and incident report for a range of days.
     *
     * `from` and `to` are calendar days (`YYYY-MM-DD`) in the organization's
     * timezone, at most 366 days apart; by default the last 30 days. A range
     * reaching today ends now. With `compare` (on by default) the totals of
     * the same number of days right before come along. `tag` keeps the
     * monitors with that tag; `monitor` narrows the report to one monitor
     * and wins over `tag`. Deleted monitors are left out of every figure. Days older than the plan's check retention have
     * no availability or response time figures.
     *
     * `format=csv` downloads one row per monitor; `format=pdf` the printed
     * report (503 when the server has no browser runner to print it).
     */
    public function __invoke(Request $request, GetReportOverviewHandler $handler, ReportExport $export): JsonResponse|Response
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'tag' => ['sometimes', 'nullable', 'string', 'max:50'],
            'monitor' => ['sometimes', 'nullable', 'uuid'],
            'compare' => ['sometimes', 'boolean'],
            'format' => ['sometimes', 'in:json,csv,pdf'],
        ]);

        $organization = TenantContext::getOrganization();
        $report = $handler(
            organization: $organization,
            from: $data['from'] ?? null,
            to: $data['to'] ?? null,
            tag: $data['tag'] ?? null,
            monitorId: $data['monitor'] ?? null,
            compare: (bool) ($data['compare'] ?? true),
        );
        $format = $data['format'] ?? 'json';

        if ($format === 'csv') {
            return response($export->csv($report), 200, [
                'Content-Type' => 'text/csv; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="'.$export->filename($report, 'csv').'"',
            ]);
        }

        if ($format === 'pdf') {
            $pdf = $export->pdf($report, $organization->name);

            if ($pdf === null) {
                return response()->json([
                    'status' => 'error',
                    'message' => __('The report cannot be printed to PDF right now. Use your browser\'s print instead.'),
                ], 503);
            }

            return response($pdf, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$export->filename($report, 'pdf').'"',
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Report fetched successfully'),
            'data' => $report,
        ]);
    }
}
