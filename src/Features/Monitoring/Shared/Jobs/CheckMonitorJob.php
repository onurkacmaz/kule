<?php

namespace Features\Monitoring\Shared\Jobs;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckRegions;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class CheckMonitorJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * A check is never retried: the next scheduled check replaces it.
     */
    public int $tries = 1;

    /**
     * @param  string|null  $region  where the check runs
     * @param  bool  $confirming  whether it confirms a failure seen from another region
     */
    public function __construct(
        public string $monitorId,
        public ?string $region = null,
        public bool $confirming = false,
    ) {}

    public function handle(MonitorProbe $probe, MonitorStatusRecorder $recorder): void
    {
        /** @var Monitor|null $monitor */
        $monitor = Monitor::query()->withoutOrganization()->find($this->monitorId);

        if (! $monitor || $monitor->is_paused || $monitor->isUnderMaintenance()) {
            return;
        }

        // Inbound monitors only change state when an alert arrives.
        if ($monitor->isInbound()) {
            return;
        }

        // A ping may have arrived between dispatching and running the job.
        if ($monitor->isHeartbeat() && ! $monitor->runIsOverdue() && $monitor->last_heartbeat_at
            && $monitor->last_heartbeat_at->gt(now()->subSeconds($monitor->interval_seconds + $monitor->heartbeat_grace_seconds))) {
            return;
        }

        $result = $probe->probe($monitor)->fromRegion($monitor->isHeartbeat() ? null : $this->region);

        // A failure seen from one region is only recorded once another region
        // sees it too, so a local network problem does not page anyone.
        if (! $result->isUp() && ! $this->confirming && ! $monitor->isHeartbeat() && $this->region !== null) {
            $other = CheckRegions::confirmationFor($monitor, $this->region);

            if ($other !== null) {
                self::dispatch($monitor->id, $other, true)->onQueue(CheckRegions::queue($other));

                return;
            }
        }

        $recorder->record($monitor, $result);
    }
}
