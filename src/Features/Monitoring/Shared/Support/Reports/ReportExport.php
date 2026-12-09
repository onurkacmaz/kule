<?php

namespace Features\Monitoring\Shared\Support\Reports;

use Features\Monitoring\Shared\Support\BrowserRunnerClient;
use Illuminate\Support\Str;

/**
 * A built report as CSV (one row per monitor) or as a printed PDF.
 */
class ReportExport
{
    public function __construct(private readonly BrowserRunnerClient $runner) {}

    public const array CSV_COLUMNS = [
        'monitor', 'target', 'uptime_percentage', 'checks', 'failed_checks', 'avg_response_time_ms', 'p95_ms',
        'incidents', 'downtime_seconds', 'mtta_seconds', 'mttr_seconds', 'slo_target', 'slo_met',
    ];

    /**
     * @param  array<string, mixed>  $report  a ReportBuilder result
     */
    public function csv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, self::CSV_COLUMNS, escape: '\\');

        foreach ($report['monitors'] as $row) {
            fputcsv($out, [
                self::cell($row['name']),
                self::cell($row['target']),
                $row['uptime_percentage'],
                $row['checks'],
                $row['failed_checks'],
                $row['avg_response_time_ms'],
                $row['p95_ms'],
                $row['incidents'],
                $row['downtime_seconds'],
                $row['mtta_seconds'],
                $row['mttr_seconds'],
                $row['slo_target'],
                $row['slo_met'] === null ? '' : ($row['slo_met'] ? 'yes' : 'no'),
            ], escape: '\\');
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * The report as a self-contained HTML page: inline styles and SVG, no
     * script and nothing loaded from elsewhere.
     *
     * @param  array<string, mixed>  $report
     */
    public function html(array $report, string $organizationName): string
    {
        return view('reports::overview-pdf', [
            'report' => $report,
            'organization' => $organizationName,
            'charts' => new ReportCharts,
        ])->render();
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function pdf(array $report, string $organizationName): ?string
    {
        return $this->runner->pdf($this->html($report, $organizationName));
    }

    public function filename(array $report, string $extension): string
    {
        $monitor = $report['filters']['monitor'] ?? null;
        $scope = $monitor === null ? '' : (Str::slug($monitor['name']) ?: 'monitor').'-';

        return "report-{$scope}{$report['range']['from']}-{$report['range']['to']}.{$extension}";
    }

    /** Spreadsheet apps run a cell that starts with = + - @ as a formula: quote it. */
    private static function cell(?string $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
