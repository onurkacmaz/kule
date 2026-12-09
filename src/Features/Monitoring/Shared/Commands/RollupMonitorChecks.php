<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorDailyStat;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\Reports\DailyRollup;
use Illuminate\Console\Command;

class RollupMonitorChecks extends Command
{
    /** How far back a backfill goes when the plan keeps checks forever. */
    public const int MAX_BACKFILL_DAYS = 400;

    protected $signature = 'monitors:rollup-checks
        {--days= : Recompute this many days, today included (default: today and yesterday)}';

    protected $description = 'Sum the checks of each organization into the daily stats the reports read';

    public function handle(DailyRollup $rollup): int
    {
        $requested = $this->option('days') === null ? null : max(1, (int) $this->option('days'));
        $organizations = 0;
        $rows = 0;

        $organizationIds = Monitor::query()->withoutOrganization()->withTrashed()->distinct()->pluck('organization_id');

        Organization::query()->withTrashed()->whereIn('id', $organizationIds)->each(function (Organization $organization) use ($rollup, $requested, &$organizations, &$rows): void {
            $timezone = (new OrganizationPreferences($organization))->timezone();
            $retention = (new MonitoringLimits($organization))->checkRetentionDaysToKeep();
            $kept = $retention < 0 ? self::MAX_BACKFILL_DAYS : $retention;

            // An organization without any stats yet (a new one, or the first
            // run after this table appeared) gets every day its checks still cover.
            $days = $requested ?? (MonitorDailyStat::query()->forOrganization($organization->id)->exists() ? 2 : $kept);

            // Never a day whose checks were (even partly) pruned: its complete
            // rows would be replaced by what is left.
            $days = max(1, min($days, $kept));

            $today = CarbonImmutable::now($timezone)->startOfDay();
            $rows += $rollup->run($organization->id, $timezone, $today->subDays($days - 1), $today);
            $organizations++;
        });

        $this->info("Rolled up {$rows} row(s) for {$organizations} organization(s).");

        return self::SUCCESS;
    }
}
