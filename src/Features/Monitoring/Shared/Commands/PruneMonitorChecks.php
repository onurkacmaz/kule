<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneMonitorChecks extends Command
{
    protected $signature = 'monitors:prune-checks';

    protected $description = 'Delete check results older than the retention period of each organization\'s plan';

    public function handle(): int
    {
        $deleted = 0;
        $screenshots = [];

        $organizationIds = MonitorCheck::query()->withoutOrganization()->distinct()->pluck('organization_id');

        Organization::query()->withTrashed()->whereIn('id', $organizationIds)->each(function (Organization $organization) use (&$deleted, &$screenshots) {
            $days = (new MonitoringLimits($organization))->checkRetentionDaysToKeep();

            if ($days < 0) {
                return;
            }

            $expired = MonitorCheck::query()
                ->forOrganization($organization->id)
                ->where('checked_at', '<', now()->subDays($days));

            // The screenshot files go with their rows.
            $screenshots = [...$screenshots, ...(clone $expired)->whereNotNull('screenshot_path')->pluck('screenshot_path')->all()];

            $deleted += $expired->delete();
        });

        if ($screenshots !== []) {
            Storage::disk('local')->delete($screenshots);
        }

        $this->info("Deleted {$deleted} check(s).");

        return self::SUCCESS;
    }
}
