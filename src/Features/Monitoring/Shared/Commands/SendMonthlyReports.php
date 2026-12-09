<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitoringSetting;
use Features\Monitoring\Shared\Notifications\MonthlyReportNotification;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\Reports\ReportBuilder;
use Features\Monitoring\Shared\Support\Reports\ReportExport;
use Features\Monitoring\Shared\Support\TeamRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

class SendMonthlyReports extends Command
{
    protected $signature = 'monitors:monthly-reports';

    protected $description = 'E-mail last month\'s report on the first of the month to the organizations that asked for it';

    public function handle(ReportBuilder $builder, ReportExport $export): int
    {
        $sent = 0;

        Organization::query()->where('is_active', true)->whereIn('id', MonitoringSetting::query()->where('monthly_report', true)->select('organization_id'))->each(function (Organization $organization) use ($builder, $export, &$sent): void {
            $local = CarbonImmutable::now((new OrganizationPreferences($organization))->timezone());

            // The first of the month at 8, in the organization's timezone; once per month.
            if ($local->day !== 1 || $local->hour !== 8 || ! Cache::add("monthly-report:{$organization->id}:{$local->format('Y-m')}", true, now()->addDays(3))) {
                return;
            }

            if (! Monitor::query()->forOrganization($organization->id)->exists()) {
                return;
            }

            $month = $local->subMonthNoOverflow()->startOfMonth();
            $report = $builder->build($organization, $month, $month->endOfMonth()->startOfDay(), null, true);
            $pdf = $export->pdf($report, $organization->name);

            Notification::send(TeamRecipients::for($organization), new MonthlyReportNotification(
                $organization->name,
                $month->format('F Y'),
                $report['range']['from'],
                $report['range']['to'],
                $report['totals'],
                $export->csv($report),
                $pdf === null ? null : base64_encode($pdf),
            ));
            $sent++;
        });

        $this->info("Sent {$sent} monthly report(s).");

        return self::SUCCESS;
    }
}
