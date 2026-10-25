<?php

namespace Features\Monitoring\Shared\Commands;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Events\MonitorStoppedFlapping;
use Features\Monitoring\Shared\Events\SuppressedOutageReleased;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Illuminate\Console\Command;

/**
 * Lifts the alert suppression of monitors once it no longer holds:
 *
 * - a flapping monitor that kept its state for the flapping window stops
 *   flapping; if it is down, its outage is alerted now;
 * - an outage held back because the parent monitor was down is alerted
 *   when the parent has been back up for RELEASE_AFTER_MINUTES and the
 *   monitor is still down.
 */
class ReviewSuppressedAlerts extends Command
{
    public const int RELEASE_AFTER_MINUTES = 5;

    protected $signature = 'incidents:review-suppressed';

    protected $description = 'Alert the outages that were held back once their monitor stops flapping or its parent is back up';

    public function handle(): int
    {
        $released = 0;

        Monitor::query()->withoutOrganization()
            ->whereNotNull('flapping_since')
            ->where('last_status_change_at', '<=', now()->subMinutes(MonitorStatusRecorder::FLAPPING_WINDOW_MINUTES))
            ->each(function (Monitor $monitor) use (&$released): void {
                $monitor->forceFill(['flapping_since' => null])->save();
                $incident = $monitor->status === MonitorStatus::DOWN ? $this->openIncident($monitor, 'flapping') : null;

                if ($incident) {
                    $this->release($monitor, $incident);
                    $released++;
                }

                event(new MonitorStoppedFlapping($monitor, $incident));
            });

        Incident::query()->withoutOrganization()
            ->where('status', IncidentStatus::OPEN->value)
            ->where('suppressed_reason', 'dependency')
            ->with(['monitor' => fn ($query) => $query->withoutOrganization()])
            ->each(function (Incident $incident) use (&$released): void {
                $monitor = $incident->monitor;

                if (! $monitor || $monitor->downAncestor() !== null) {
                    return;
                }

                $parent = $incident->suppressed_by_monitor_id
                    ? Monitor::query()->withoutOrganization()->find($incident->suppressed_by_monitor_id)
                    : null;

                // Give the monitor a few checks to recover with its parent.
                if ($parent && $parent->last_status_change_at?->gt(now()->subMinutes(self::RELEASE_AFTER_MINUTES))) {
                    return;
                }

                $this->release($monitor, $incident);
                $released++;
            });

        $this->info("Released {$released} suppressed outage(s).");

        return self::SUCCESS;
    }

    private function openIncident(Monitor $monitor, string $reason): ?Incident
    {
        return Incident::query()->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('status', IncidentStatus::OPEN->value)
            ->where('suppressed_reason', $reason)
            ->latest('started_at')
            ->first();
    }

    private function release(Monitor $monitor, Incident $incident): void
    {
        $incident->forceFill(['suppressed_reason' => null, 'suppressed_by_monitor_id' => null])->save();

        event(new SuppressedOutageReleased($monitor, $incident));
    }
}
