<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Illuminate\Support\Facades\DB;

/**
 * Stores the result of a check and moves the monitor between states:
 *
 *   pending/up --(failure_threshold consecutive failures)--> down (opens an incident)
 *   down       --(one successful check)--------------------> up   (resolves it)
 */
class MonitorStatusRecorder
{
    public function record(Monitor $monitor, CheckResult $result): MonitorCheck
    {
        $events = [];

        $check = DB::transaction(function () use ($monitor, $result, &$events) {
            /** @var Monitor $monitor */
            $monitor = Monitor::query()->withoutOrganization()->lockForUpdate()->findOrFail($monitor->id);

            /** @var MonitorCheck $check */
            $check = MonitorCheck::query()->create([
                'organization_id' => $monitor->organization_id,
                'monitor_id' => $monitor->id,
                'status' => $result->status,
                'status_code' => $result->statusCode,
                'response_time_ms' => $result->responseTimeMs,
                'error' => $result->error,
                'checked_at' => $result->checkedAt,
            ]);

            $monitor->last_checked_at = $result->checkedAt;

            if ($result->isUp()) {
                $events[] = $this->markUp($monitor, $result);
            } else {
                $events[] = $this->markFailure($monitor, $result);
            }

            $monitor->save();

            return $check;
        });

        foreach (array_filter($events) as $event) {
            event($event);
        }

        return $check;
    }

    private function markUp(Monitor $monitor, CheckResult $result): ?MonitorRecovered
    {
        $monitor->consecutive_failures = 0;

        if ($monitor->status === MonitorStatus::UP) {
            return null;
        }

        $wasDown = $monitor->status === MonitorStatus::DOWN;

        $monitor->status = MonitorStatus::UP;
        $monitor->last_status_change_at = $result->checkedAt;

        if (! $wasDown) {
            return null;
        }

        /** @var Incident|null $incident */
        $incident = Incident::query()->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('status', IncidentStatus::OPEN->value)
            ->latest('started_at')
            ->first();

        $incident?->forceFill([
            'status' => IncidentStatus::RESOLVED,
            'resolved_at' => $result->checkedAt,
        ])->save();

        return new MonitorRecovered($monitor, $incident);
    }

    private function markFailure(Monitor $monitor, CheckResult $result): ?MonitorWentDown
    {
        $monitor->consecutive_failures++;

        if ($monitor->status === MonitorStatus::DOWN || $monitor->consecutive_failures < $monitor->failure_threshold) {
            return null;
        }

        $monitor->status = MonitorStatus::DOWN;
        $monitor->last_status_change_at = $result->checkedAt;

        /** @var Incident $incident */
        $incident = Incident::query()->create([
            'organization_id' => $monitor->organization_id,
            'monitor_id' => $monitor->id,
            'status' => IncidentStatus::OPEN,
            'cause' => $result->error,
            'started_at' => $result->checkedAt,
        ]);

        return new MonitorWentDown($monitor, $incident);
    }
}
