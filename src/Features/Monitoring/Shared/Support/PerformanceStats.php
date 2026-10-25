<?php

namespace Features\Monitoring\Shared\Support;

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\CheckStatus;

/**
 * Response time percentiles of a monitor's successful checks, in buckets.
 */
class PerformanceStats
{
    /**
     * Period => [length in hours, bucket in hours].
     */
    public const array PERIODS = ['24h' => [24, 1], '7d' => [168, 6], '30d' => [720, 24]];

    /**
     * @return array{period: string, bucket_hours: int, regions: list<string>, buckets: list<array<string, mixed>>, summary: array<string, int|null>}
     */
    public function forMonitor(Monitor $monitor, string $period): array
    {
        [$hours, $bucketHours] = self::PERIODS[$period] ?? self::PERIODS['24h'];
        $bucketSeconds = $bucketHours * 3600;
        $end = CarbonImmutable::now()->startOfHour()->addHour();
        $start = $end->subHours($hours);

        $times = [];
        $all = [];

        MonitorCheck::query()->withoutOrganization()
            ->where('monitor_id', $monitor->id)
            ->where('status', CheckStatus::UP->value)
            ->whereNotNull('response_time_ms')
            ->where('checked_at', '>=', $start)
            ->where('checked_at', '<', $end)
            ->select(['id', 'response_time_ms', 'region', 'checked_at'])
            ->lazyById(2000)
            ->each(function (MonitorCheck $check) use (&$times, &$all, $start, $bucketSeconds): void {
                $index = intdiv($check->checked_at->getTimestamp() - $start->getTimestamp(), $bucketSeconds);
                $times[$index]['all'][] = $check->response_time_ms;
                $times[$index][$check->region ?? 'default'][] = $check->response_time_ms;
                $all[] = $check->response_time_ms;
            });

        $regions = collect($times)->flatMap(fn (array $bucket) => array_keys($bucket))->unique()->reject(fn ($key) => $key === 'all')->sort()->values()->all();
        $buckets = [];

        for ($index = 0; $index < intdiv($hours, $bucketHours); $index++) {
            $buckets[] = [
                'starts_at' => $start->addSeconds($index * $bucketSeconds)->toIso8601String(),
                ...self::percentiles($times[$index]['all'] ?? []),
                'regions' => count($regions) > 1
                    ? collect($regions)->mapWithKeys(fn (string $region) => [$region => self::percentiles($times[$index][$region] ?? [])])->all()
                    : (object) [],
            ];
        }

        return [
            'period' => $period,
            'bucket_hours' => $bucketHours,
            'regions' => count($regions) > 1 ? $regions : [],
            'buckets' => $buckets,
            'summary' => self::percentiles($all),
        ];
    }

    /**
     * @param  list<int>  $values
     * @return array{checks: int, p50: int|null, p95: int|null, p99: int|null}
     */
    public static function percentiles(array $values): array
    {
        sort($values);
        $count = count($values);
        $at = fn (float $rank) => $count === 0 ? null : $values[(int) max(0, ceil($rank * $count) - 1)];

        return ['checks' => $count, 'p50' => $at(0.5), 'p95' => $at(0.95), 'p99' => $at(0.99)];
    }
}
