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
     * Availability and response time of a monitor over a period. Checks that
     * could not say anything (an unreachable browser runner) count towards
     * neither the uptime nor the failures.
     *
     * @return array{checks: int, failed: int, uptime_percentage: float|null, avg_response_time_ms: int|null}
     */
    public function stats(Monitor $monitor, Carbon|CarbonImmutable $from, Carbon|CarbonImmutable $to): array
    {
        $row = $this->checks($monitor, $from, $to)
            ->selectRaw(
                'count(*) as total, sum(case when status = ? then 1 else 0 end) as up_count, sum(case when status = ? then 1 else 0 end) as down_count, avg(response_time_ms) as avg_ms',
                [CheckStatus::UP->value, CheckStatus::DOWN->value]
            )
            ->toBase()
            ->first();

        $total = (int) ($row->total ?? 0);
        $up = (int) ($row->up_count ?? 0);
        $down = (int) ($row->down_count ?? 0);

        return [
            'checks' => $total,
            'failed' => $down,
            'uptime_percentage' => $up + $down > 0 ? round($up / ($up + $down) * 100, 3) : null,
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
        return $this->dailyFor([$monitor->id], $days, $timezone)[$monitor->id];
    }

    /**
     * Availability per calendar day of several monitors, with one query.
     *
     * Each check is put in its day by comparing it with the day boundaries of
     * the timezone (computed here, so it works on every database and for
     * timezones with half-hour offsets).
     *
     * @param  iterable<string>  $monitorIds
     * @return array<string, list<array{date: string, checks: int, failed: int, uptime_percentage: float|null, avg_response_time_ms: int|null}>>
     */
    public function dailyFor(iterable $monitorIds, int $days, string $timezone): array
    {
        $ids = collect($monitorIds)->values()->all();
        $today = CarbonImmutable::now($timezone)->startOfDay();

        /** @var list<array{date: string, from: CarbonImmutable, to: CarbonImmutable}> $windows */
        $windows = [];
        for ($offset = $days - 1; $offset >= 0; $offset--) {
            $start = $today->subDays($offset);
            $windows[] = ['date' => $start->toDateString(), 'from' => $start->utc(), 'to' => $start->endOfDay()->utc()];
        }

        $rows = collect();

        if ($ids !== [] && $windows !== []) {
            $cases = [];
            $bindings = [];
            foreach ($windows as $index => $window) {
                $cases[] = "when checked_at >= ? and checked_at <= ? then {$index}";
                array_push($bindings, $window['from'], $window['to']);
            }

            $rows = MonitorCheck::query()
                ->withoutOrganization()
                ->whereIn('monitor_id', $ids)
                ->whereBetween('checked_at', [$windows[0]['from'], end($windows)['to']])
                ->selectRaw(
                    'monitor_id, case '.implode(' ', $cases).' end as day_index, count(*) as total, '
                    .'sum(case when status = ? then 1 else 0 end) as up_count, sum(case when status = ? then 1 else 0 end) as down_count, avg(response_time_ms) as avg_ms',
                    [...$bindings, CheckStatus::UP->value, CheckStatus::DOWN->value]
                )
                ->groupByRaw('monitor_id, day_index')
                ->toBase()
                ->get()
                ->groupBy('monitor_id');
        }

        $result = [];
        foreach ($ids as $id) {
            $byDay = ($rows[$id] ?? collect())->keyBy(fn ($row) => (int) $row->day_index);

            $result[$id] = array_map(function (int $index) use ($windows, $byDay) {
                $row = $byDay[$index] ?? null;
                $total = (int) ($row->total ?? 0);
                $up = (int) ($row->up_count ?? 0);
                $down = (int) ($row->down_count ?? 0);

                return [
                    'date' => $windows[$index]['date'],
                    'checks' => $total,
                    'failed' => $down,
                    'uptime_percentage' => $up + $down > 0 ? round($up / ($up + $down) * 100, 3) : null,
                    'avg_response_time_ms' => $row?->avg_ms !== null ? (int) round((float) $row->avg_ms) : null,
                ];
            }, array_keys($windows));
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
