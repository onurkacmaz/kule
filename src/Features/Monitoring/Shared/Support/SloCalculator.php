<?php

namespace Features\Monitoring\Shared\Support;

use Carbon\CarbonInterface;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

/**
 * Downtime and error budget of a monitor over a period, from its incidents.
 */
class SloCalculator
{
    public const int PERIOD_DAYS = 30;

    /**
     * Seconds the monitor was down between two moments: its incidents,
     * clipped to the period.
     */
    public function downtimeSeconds(Monitor $monitor, CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) Incident::query()
            ->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('started_at', '<', $to)
            ->where(fn ($query) => $query->whereNull('resolved_at')->orWhere('resolved_at', '>', $from))
            ->get(['started_at', 'resolved_at'])
            ->sum(function (Incident $incident) use ($from, $to): int {
                $start = $incident->started_at->max($from);
                $end = ($incident->resolved_at ?? now())->min($to);

                return max(0, (int) $start->diffInSeconds($end, false));
            });
    }

    /**
     * @return array{target: float, period_days: int, allowed_downtime_seconds: int, downtime_seconds: int, remaining_seconds: int, budget_used_percentage: float, met: bool}|null
     */
    public function budget(Monitor $monitor): ?array
    {
        if ($monitor->slo_target === null) {
            return null;
        }

        $to = now();
        $from = $to->copy()->subDays(self::PERIOD_DAYS);
        $target = (float) $monitor->slo_target;
        $allowed = (int) round(self::PERIOD_DAYS * 86400 * (100 - $target) / 100);
        $downtime = $this->downtimeSeconds($monitor, $from, $to);

        return [
            'target' => $target,
            'period_days' => self::PERIOD_DAYS,
            'allowed_downtime_seconds' => $allowed,
            'downtime_seconds' => $downtime,
            'remaining_seconds' => $allowed - $downtime,
            'budget_used_percentage' => $allowed > 0 ? round($downtime / $allowed * 100, 1) : ($downtime > 0 ? 100.0 : 0.0),
            'met' => $downtime <= $allowed,
        ];
    }
}
