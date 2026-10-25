<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitoringSetting;
use Features\Monitoring\Shared\Notifications\WeeklyReportNotification;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\TeamRecipients;
use Features\Monitoring\Shared\Support\UptimeCalculator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

class SendWeeklyReports extends Command
{
    protected $signature = 'monitors:weekly-reports';

    protected $description = 'E-mail the weekly uptime summary to organizations where it is Monday morning';

    public function handle(UptimeCalculator $uptime): int
    {
        $sent = 0;

        Organization::query()->where('is_active', true)->whereIn('id', MonitoringSetting::query()->where('weekly_report', true)->select('organization_id'))->each(function (Organization $organization) use ($uptime, &$sent): void {
            $preferences = new OrganizationPreferences($organization);
            $local = CarbonImmutable::now($preferences->timezone());

            // Mondays at 8, in the organization's timezone; once per week.
            if (! $local->isMonday() || $local->hour !== 8 || ! Cache::add("weekly-report:{$organization->id}:{$local->format('o-W')}", true, now()->addDays(2))) {
                return;
            }

            $to = $local->startOfDay();
            $from = $to->subDays(7);
            $monitors = Monitor::query()->forOrganization($organization->id)->orderBy('name')->get();

            if ($monitors->isEmpty()) {
                return;
            }

            $rows = $monitors->map(fn (Monitor $monitor) => [
                'name' => $monitor->name,
                'uptime_percentage' => $uptime->stats($monitor, $from->utc(), $to->utc())['uptime_percentage'],
                'incidents' => Incident::query()->withoutOrganization()->where('monitor_id', $monitor->id)->whereBetween('started_at', [$from->utc(), $to->utc()])->count(),
            ])->all();

            Notification::send(TeamRecipients::for($organization), new WeeklyReportNotification($organization->name, $from->toDateString(), $to->subDay()->toDateString(), $rows));
            $sent++;
        });

        $this->info("Sent {$sent} weekly report(s).");

        return self::SUCCESS;
    }
}
