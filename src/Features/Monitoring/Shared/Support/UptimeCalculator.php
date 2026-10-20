<?php

namespace Features\Monitoring\Shared\Support;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Illuminate\Database\Eloquent\Builder;

class UptimeCalculator
{
    /**
     * Availability and response time of a monitor over a period.
     *
     * @return array{checks: int, failed: int, uptime_percentage: float|null, avg_response_time_ms: int|null}
     */
    public function stats(Monitor $monitor, Carbon|CarbonImmutable $from, Carbon|CarbonImmutable $to): array
    {
        $row = $this->checks($monitor, $from, $to)
            ->selectRaw(
                'count(*) as total, sum(case when status = ? then 1 else 0 end) as up_count, avg(response_time_ms) as avg_ms',
                [CheckStatus::UP->value]
            )
            ->toBase()
            ->first();

        $total = (int) ($row->total ?? 0);
        $up = (int) ($row->up_count ?? 0);

        return [
            'checks' => $total,
            'failed' => $total - $up,
            'uptime_percentage' => $total > 0 ? round($up / $total * 100, 3) : null,
            'avg_response_time_ms' => $row?->avg_ms !== null ? (int) round((float) $row->avg_ms) : null,
        ];
    }

    /**
     * Response time percentiles (nearest rank) over a period.
     *
     * @return array{p50: int|null, p95: int|null, p99: int|null}
     */
    public function percentiles(Monitor $monitor, Carbon|CarbonImmutable $from, Carbon|CarbonImmutable $to): array
    {
        $times = $this->checks($monitor, $from, $to)
            ->whereNotNull('response_time_ms')
            ->orderBy('response_time_ms')
            ->pluck('response_time_ms')
            ->map(fn ($value) => (int) $value)
            ->values();

        $rank = function (int $percentile) use ($times): ?int {
            if ($times->isEmpty()) {
                return null;
            }

            $index = (int) ceil($percentile / 100 * $times->count()) - 1;

            return $times[max(0, $index)];
        };

        return ['p50' => $rank(50), 'p95' => $rank(95), 'p99' => $rank(99)];
    }

    /**
     * Availability per calendar day in the given timezone, oldest day first.
     *
     * @return list<array{date: string, checks: int, failed: int, uptime_percentage: float|null, avg_response_time_ms: int|null}>
     */
    public function daily(Monitor $monitor, int $days, string $timezone): array
    {
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $result = [];

        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $start = $today->subDays($offset);
            $end = $start->endOfDay();

            $result[] = [
                'date' => $start->toDateString(),
                ...$this->stats($monitor, $start->utc(), $end->utc()),
            ];
        }

        return $result;
    }

    private function checks(Monitor $monitor, Carbon|CarbonImmutable $from, Carbon|CarbonImmutable $to): Builder
    {
        return MonitorCheck::query()
            ->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->whereBetween('checked_at', [$from, $to]);
    }
}
