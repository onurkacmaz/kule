<?php

namespace Features\Monitoring\Shared\Support\Reports;

/**
 * Response times counted in fixed buckets. Percentiles do not add up (the
 * p95 of a month is not the mean of its daily p95s) but bucket counts do: the
 * daily rollup keeps one histogram per day, and any period's percentiles are
 * read off the sum of its days.
 */
final class ResponseHistogram
{
    /**
     * Upper bounds (exclusive, in ms) of every bucket but the last, which is
     * open-ended: 18 buckets, finer where response times usually are.
     */
    public const array BOUNDS = [50, 100, 150, 200, 300, 400, 500, 750, 1000, 1500, 2000, 3000, 5000, 7500, 10000, 15000, 30000];

    /** @return list<int> */
    public static function empty(): array
    {
        return array_fill(0, count(self::BOUNDS) + 1, 0);
    }

    /**
     * One `sum(case …)` per bucket, named h0, h1, …, counting the successful
     * checks with a response time. Plain SQL: it runs on every database.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function sqlColumns(string $upStatus): array
    {
        $columns = [];
        $bindings = [];
        $lower = 0;

        foreach ([...self::BOUNDS, null] as $index => $upper) {
            $range = $upper === null ? 'response_time_ms >= ?' : 'response_time_ms >= ? and response_time_ms < ?';
            $columns[] = "sum(case when status = ? and {$range} then 1 else 0 end) as h{$index}";
            array_push($bindings, $upStatus, $lower, ...($upper === null ? [] : [$upper]));
            $lower = $upper;
        }

        return [implode(', ', $columns), $bindings];
    }

    /**
     * @param  object  $row  a query row with the h0… columns
     * @return list<int>
     */
    public static function fromRow(object $row): array
    {
        return array_map(fn (int $index) => (int) ($row->{"h{$index}"} ?? 0), array_keys(self::empty()));
    }

    /**
     * @param  list<int>|null  $into
     * @param  list<int>|null  $add
     * @return list<int>
     */
    public static function merge(?array $into, ?array $add): array
    {
        $result = $into ?? self::empty();

        foreach ($add ?? [] as $index => $count) {
            $result[$index] = ($result[$index] ?? 0) + (int) $count;
        }

        return $result;
    }

    /**
     * The value under which `percentile` of the counted checks fall, placed
     * inside its bucket by linear interpolation; null without checks. The
     * open-ended last bucket answers its lower bound.
     *
     * @param  list<int>  $counts
     */
    public static function percentile(array $counts, float $percentile): ?int
    {
        $total = array_sum($counts);

        if ($total === 0) {
            return null;
        }

        $rank = max(1, (int) ceil($percentile / 100 * $total));
        $seen = 0;

        foreach ($counts as $index => $count) {
            if ($count === 0 || $seen + $count < $rank) {
                $seen += $count;

                continue;
            }

            $lower = $index === 0 ? 0 : self::BOUNDS[$index - 1];
            $upper = self::BOUNDS[$index] ?? null;

            if ($upper === null) {
                return $lower;
            }

            return (int) round($lower + ($upper - $lower) * ($rank - $seen - 0.5) / $count);
        }

        return null;
    }

    /**
     * @param  list<int>  $counts
     * @return array{p50: int|null, p95: int|null, p99: int|null}
     */
    public static function summary(array $counts): array
    {
        return [
            'p50' => self::percentile($counts, 50),
            'p95' => self::percentile($counts, 95),
            'p99' => self::percentile($counts, 99),
        ];
    }
}
