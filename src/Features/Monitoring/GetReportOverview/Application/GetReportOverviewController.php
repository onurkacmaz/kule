<?php

namespace Features\Monitoring\GetReportOverview\Application;

use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\Reports\ReportBuilder;
use Features\Monitoring\Shared\Support\Reports\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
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
    public function __invoke(Request $request, ReportBuilder $builder, ReportExport $export): JsonResponse|Response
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
        $timezone = (new OrganizationPreferences($organization))->timezone();
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], $timezone)->min($today) : $today;
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], $timezone) : $to->subDays(29);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => __('The start of the range must be on or before its end.')]);
        }

        if ((int) round($from->diffInDays($to)) + 1 > ReportBuilder::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => __('A report covers at most :days days.', ['days' => ReportBuilder::MAX_DAYS])]);
        }

        $tag = isset($data['tag']) && $data['tag'] !== '' ? mb_strtolower($data['tag']) : null;
        $monitorId = $data['monitor'] ?? null;

        // Another organization's monitor reads as missing.
        abort_if($monitorId !== null && ! Monitor::query()->forOrganization($organization->id)->withTrashed()->whereKey($monitorId)->exists(), 404);

        $report = $builder->build($organization, $from, $to, $monitorId === null ? $tag : null, (bool) ($data['compare'] ?? true), $monitorId);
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
