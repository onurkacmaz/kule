<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Console\Command;

class PruneMonitorChecks extends Command
{
    protected $signature = 'monitors:prune-checks';

    protected $description = 'Delete check results older than the retention period of each organization\'s plan';

    public function handle(): int
    {
        $deleted = 0;

        $organizationIds = MonitorCheck::query()->withoutOrganization()->distinct()->pluck('organization_id');

        Organization::query()->withTrashed()->whereIn('id', $organizationIds)->each(function (Organization $organization) use (&$deleted) {
            $days = (new MonitoringLimits($organization))->checkRetentionDaysToKeep();

            if ($days < 0) {
                return;
            }

            $deleted += MonitorCheck::query()
                ->forOrganization($organization->id)
                ->where('checked_at', '<', now()->subDays($days))
                ->delete();
        });

        $this->info("Deleted {$deleted} check(s).");

        return self::SUCCESS;
    }
}
