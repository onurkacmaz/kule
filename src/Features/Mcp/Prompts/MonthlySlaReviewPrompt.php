<?php

namespace Features\Mcp\Prompts;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Laravel\Mcp\Server\Prompts\Argument;

final class MonthlySlaReviewPrompt extends KulePrompt
{
    protected string $name = 'monthly_sla_review';

    protected string $title = 'Monthly SLA review';

    protected string $description = 'Review monthly SLA/SLO attainment, error budgets and repeat breaches for the organization.';

    protected string $permission = 'reports.read';

    public function arguments(): array
    {
        return [
            new Argument('month', 'Month as YYYY-MM. Defaults to the current month in the organization time zone.', required: false),
        ];
    }

    protected function rules(): array
    {
        return [
            'month' => ['sometimes', 'nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ];
    }

    protected function text(Organization $organization, array $arguments): string
    {
        $timezone = $this->timezone($organization);
        $month = $arguments['month'] ?? now($timezone)->format('Y-m');
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $month.'-01', $timezone);
        $end = $start->endOfMonth();
        $today = now($timezone)->startOfDay();
        $to = $end->greaterThan($today) ? $today : $end;

        return $this->render(<<<'TEXT'
Review SLA and SLO performance for the connected Kule organization.
{{context}} Review month: {{month}} (calendar dates {{from}} to {{to}} in the organization time zone).

Steps:
1. Call get_sla_report with month "{{month}}", page 1 and per_page 25.
2. Call get_report_overview with from "{{from}}", to "{{to}}" and compare true if a comparison with the preceding period is useful.
3. Identify monitors that missed their SLO, monitors with the largest downtime, error budget usage, and any repeated incident causes using get_incident_summary or get_downtime_breakdown when available.
4. Summarize: monthly totals, breaches by monitor, error budget impact, repeat offenders, and concrete remediation actions ranked by risk.

If a monitor has no SLO target, say so rather than assuming one. Do not treat missing days as zero uptime unless the report explicitly says so.
TEXT, $organization, [
            '{{month}}' => $month,
            '{{from}}' => $start->toDateString(),
            '{{to}}' => $to->toDateString(),
        ]);
    }
}
