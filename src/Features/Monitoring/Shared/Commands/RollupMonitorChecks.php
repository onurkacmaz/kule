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
use Illuminate\Support\Facades\Cache;

class RollupMonitorChecks extends Command
{
    /** How far back a backfill goes when the plan keeps checks forever. */
    public const int MAX_BACKFILL_DAYS = 400;

    /** When the last run finished, so a run after the scheduler stopped catches up on every day missed. */
    public const string LAST_RUN_KEY = 'monitors:rollup-checks:last-run';

    protected $signature = 'monitors:rollup-checks
        {--days= : Recompute this many days, today included (default: today and yesterday)}';

    protected $description = 'Sum the checks of each organization into the daily stats the reports read';

    public function handle(DailyRollup $rollup): int
    {
        $requested = $this->option('days') === null ? null : max(1, (int) $this->option('days'));
        $organizations = 0;
        $rows = 0;

        $lastRun = Cache::get(self::LAST_RUN_KEY);
        $lastRun = is_int($lastRun) ? CarbonImmutable::createFromTimestamp($lastRun) : null;

        $organizationIds = Monitor::query()->withoutOrganization()->withTrashed()->distinct()->pluck('organization_id');

        Organization::query()->withTrashed()->whereIn('id', $organizationIds)->each(function (Organization $organization) use ($rollup, $requested, $lastRun, &$organizations, &$rows): void {
            $timezone = (new OrganizationPreferences($organization))->timezone();
            $retention = (new MonitoringLimits($organization))->checkRetentionDaysToKeep();
            $kept = $retention < 0 ? self::MAX_BACKFILL_DAYS : $retention;

            $today = CarbonImmutable::now($timezone)->startOfDay();
            $days = $requested ?? $this->daysToCover($organization, $timezone, $today, $lastRun, $kept);

            // Never a day whose checks were (even partly) pruned: its complete
            // rows would be replaced by what is left.
            $days = max(1, min($days, $kept));

            $rows += $rollup->run($organization->id, $timezone, $today->subDays($days - 1), $today);
            $organizations++;
        });

        Cache::forever(self::LAST_RUN_KEY, CarbonImmutable::now()->getTimestamp());

        $this->info("Rolled up {$rows} row(s) for {$organizations} organization(s).");

        return self::SUCCESS;
    }

    /**
     * Today and yesterday, or back to the day of the last run when the
     * scheduler was stopped for longer. An organization without any stats yet
     * (a new one, or the first run after this table appeared) gets every day
     * its checks still cover; without a record of the last run, it goes back to
     * the latest day already rolled up.
     */
    private function daysToCover(Organization $organization, string $timezone, CarbonImmutable $today, ?CarbonImmutable $lastRun, int $kept): int
    {
        $latest = MonitorDailyStat::query()->forOrganization($organization->id)->max('date');

        if ($latest === null) {
            return $kept;
        }

        $since = $lastRun?->setTimezone($timezone)->startOfDay() ?? CarbonImmutable::parse($latest, $timezone)->startOfDay();

        return max(2, (int) $since->diffInDays($today) + 1);
    }
}
