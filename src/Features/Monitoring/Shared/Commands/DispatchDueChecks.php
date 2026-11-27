<?php

namespace Features\Monitoring\Shared\Commands;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Jobs\CheckMonitorJob;
use Features\Monitoring\Shared\Support\CheckRegions;
use Features\Subscription\Shared\Support\UsageTracker;
use Illuminate\Console\Command;

class DispatchDueChecks extends Command
{
    protected $signature = 'monitors:dispatch';

    protected $description = 'Queue a check for every monitor that is due';

    public function handle(): int
    {
        $now = now();

        $monitors = Monitor::query()
            ->withoutOrganization()
            ->where('is_paused', false)
            // Inbound monitors only change state when an alert arrives.
            ->where('type', '!=', MonitorType::INBOUND->value)
            ->where(fn ($query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', $now))
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            // Monitors under maintenance are not checked; they catch up when it ends.
            ->whereDoesntHave('maintenanceWindows', fn ($query) => $query->withoutOrganization()->active())
            ->orderBy('next_check_at')
            ->limit((int) config('monitoring.dispatch_batch_size', 500))
            ->get();

        $requestsPerOrganization = [];

        foreach ($monitors as $monitor) {
            // Claim the monitor so the next run does not queue it again.
            $monitor->forceFill(['next_check_at' => $monitor->nextCheckFrom($now)])->save();

            // Heartbeats are only overdue pings: no region to check them from.
            $region = $monitor->isHeartbeat() ? null : CheckRegions::next($monitor);

            CheckMonitorJob::dispatch($monitor->id, $region)->onQueue($region ? CheckRegions::queue($region) : null);

            if (! $monitor->isHeartbeat()) {
                $requestsPerOrganization[$monitor->organization_id] = ($requestsPerOrganization[$monitor->organization_id] ?? 0) + 1;
            }
        }

        // Outgoing requests are metered with the boilerplate's usage tracker.
        foreach ($requestsPerOrganization as $organizationId => $count) {
            $organization = Organization::query()->find($organizationId);

            if ($organization) {
                (new UsageTracker($organization))->track('checks', $count);
            }
        }

        $this->info("Dispatched {$monitors->count()} check(s).");

        return self::SUCCESS;
    }
}
