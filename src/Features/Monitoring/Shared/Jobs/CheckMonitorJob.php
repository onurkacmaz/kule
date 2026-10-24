<?php

namespace Features\Monitoring\Shared\Jobs;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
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

    public function __construct(public string $monitorId)
    {
        //
    }

    public function handle(MonitorProbe $probe, MonitorStatusRecorder $recorder): void
    {
        /** @var Monitor|null $monitor */
        $monitor = Monitor::query()->withoutOrganization()->find($this->monitorId);

        if (! $monitor || $monitor->is_paused || $monitor->isUnderMaintenance()) {
            return;
        }

        // A ping may have arrived between dispatching and running the job.
        if ($monitor->isHeartbeat() && $monitor->last_heartbeat_at
            && $monitor->last_heartbeat_at->gt(now()->subSeconds($monitor->interval_seconds + $monitor->heartbeat_grace_seconds))) {
            return;
        }

        $recorder->record($monitor, $probe->probe($monitor));
    }
}
