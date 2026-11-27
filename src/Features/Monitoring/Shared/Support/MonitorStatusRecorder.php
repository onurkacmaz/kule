<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Events\MonitorDegraded;
use Features\Monitoring\Shared\Events\MonitorPerformanceRecovered;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorStartedFlapping;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Illuminate\Support\Facades\DB;

/**
 * Stores the result of a check and moves the monitor between states:
 *
 *   pending/up/degraded --(failure_threshold consecutive failures)--> down (opens an incident)
 *   down                --(one successful check)--------------------> up   (resolves it)
 *   up                  --(failure_threshold consecutive slow checks)--> degraded
 *   degraded            --(one fast check)--------------------------> up
 *
 * A slow check is still a successful one: it counts as up in the uptime.
 *
 * Nobody is alerted about an incident when the monitor's parent is down
 * already, or when the monitor flaps: FLAPPING_INCIDENTS incidents within
 * FLAPPING_WINDOW_MINUTES alert once (monitor.flapping), and the alerts stay
 * quiet until the monitor holds a state for that long (monitors:check-flapping).
 */
class MonitorStatusRecorder
{
    public const int FLAPPING_INCIDENTS = 3;

    public const int FLAPPING_WINDOW_MINUTES = 30;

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
                'response_headers' => $result->responseHeaders,
                'response_body' => $result->responseBody,
                'steps' => $result->steps,
                'region' => $result->region,
                'checked_at' => $result->checkedAt,
            ]);

            $monitor->last_checked_at = $result->checkedAt;

            if ($result->isUp()) {
                $events[] = $this->markUp($monitor, $result);
            } else {
                array_push($events, ...$this->markFailure($monitor, $result));
            }

            $monitor->save();

            return $check;
        });

        foreach (array_filter($events) as $event) {
            event($event);
        }

        return $check;
    }

    private function markUp(Monitor $monitor, CheckResult $result): MonitorRecovered|MonitorDegraded|MonitorPerformanceRecovered|null
    {
        $monitor->consecutive_failures = 0;

        if ($monitor->status === MonitorStatus::UP || $monitor->status === MonitorStatus::DEGRADED) {
            return $this->trackSpeed($monitor, $result);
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

    private function trackSpeed(Monitor $monitor, CheckResult $result): MonitorDegraded|MonitorPerformanceRecovered|null
    {
        $slow = $monitor->degraded_threshold_ms !== null
            && $result->responseTimeMs !== null
            && $result->responseTimeMs > $monitor->degraded_threshold_ms;

        if (! $slow) {
            $monitor->consecutive_slow_checks = 0;

            if ($monitor->status !== MonitorStatus::DEGRADED) {
                return null;
            }

            $monitor->status = MonitorStatus::UP;
            $monitor->last_status_change_at = $result->checkedAt;

            return new MonitorPerformanceRecovered($monitor, (int) $result->responseTimeMs);
        }

        $monitor->consecutive_slow_checks++;

        if ($monitor->status === MonitorStatus::DEGRADED || $monitor->consecutive_slow_checks < $monitor->failure_threshold) {
            return null;
        }

        $monitor->status = MonitorStatus::DEGRADED;
        $monitor->last_status_change_at = $result->checkedAt;

        return new MonitorDegraded($monitor, (int) $result->responseTimeMs);
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: bool} reason, monitor that explains it, whether the monitor started flapping
     */
    private function suppression(Monitor $monitor): array
    {
        if ($ancestor = $monitor->downAncestor()) {
            return ['dependency', $ancestor->id, false];
        }

        if ($monitor->flapping_since !== null) {
            return ['flapping', null, false];
        }

        $recent = Incident::query()->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('started_at', '>=', now()->subMinutes(self::FLAPPING_WINDOW_MINUTES))
            ->count();

        if ($recent + 1 >= self::FLAPPING_INCIDENTS) {
            $monitor->flapping_since = now();

            return ['flapping', null, true];
        }

        return [null, null, false];
    }

    /**
     * @return list<MonitorWentDown|MonitorStartedFlapping>
     */
    private function markFailure(Monitor $monitor, CheckResult $result): array
    {
        $monitor->consecutive_failures++;
        $monitor->consecutive_slow_checks = 0;

        if ($monitor->status === MonitorStatus::DOWN || $monitor->consecutive_failures < $monitor->failure_threshold) {
            return [];
        }

        $monitor->status = MonitorStatus::DOWN;
        $monitor->last_status_change_at = $result->checkedAt;

        [$reason, $explainedBy, $startedFlapping] = $this->suppression($monitor);

        /** @var Incident $incident */
        $incident = Incident::query()->create([
            'organization_id' => $monitor->organization_id,
            'monitor_id' => $monitor->id,
            'status' => IncidentStatus::OPEN,
            'cause' => $result->error,
            'started_at' => $result->checkedAt,
            'suppressed_reason' => $reason,
            'suppressed_by_monitor_id' => $explainedBy,
        ]);

        return array_values(array_filter([
            new MonitorWentDown($monitor, $incident),
            $startedFlapping ? new MonitorStartedFlapping($monitor, $incident) : null,
        ]));
    }
}
