<?php

namespace Features\Monitoring\Shared\Support\Reports;

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorDailyStat;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sums an organization's raw checks into monitor_daily_stats: one row per
 * monitor, calendar day (in the organization's timezone) and region.
 *
 * A day is recomputed whole from its checks, so running it again is safe;
 * the caller must not recompute days whose checks were already pruned, or
 * their rows would be replaced by nothing.
 */
class DailyRollup
{
    /**
     * Recompute every day from `$from` to `$to` (inclusive, local dates).
     *
     * @return int the rows written
     */
    public function run(string $organizationId, string $timezone, CarbonImmutable $from, CarbonImmutable $to): int
    {
        $written = 0;
        $day = CarbonImmutable::parse($from->toDateString(), $timezone)->startOfDay();
        $last = CarbonImmutable::parse($to->toDateString(), $timezone)->startOfDay();

        while ($day->lessThanOrEqualTo($last)) {
            $written += $this->day($organizationId, $day);
            $day = $day->addDay();
        }

        return $written;
    }

    private function day(string $organizationId, CarbonImmutable $day): int
    {
        $up = CheckStatus::UP->value;
        $down = CheckStatus::DOWN->value;
        [$histogramColumns, $histogramBindings] = ResponseHistogram::sqlColumns($up);

        $aggregates = MonitorCheck::query()
            ->withoutOrganization()
            ->where('organization_id', $organizationId)
            ->where('checked_at', '>=', $day->utc())
            ->where('checked_at', '<', $day->addDay()->utc())
            ->selectRaw(
                "monitor_id, coalesce(region, '') as region_key, count(*) as total, "
                .'sum(case when status = ? then 1 else 0 end) as up_count, '
                .'sum(case when status = ? then 1 else 0 end) as down_count, '
                .'sum(case when status = ? and status_code >= 400 and status_code < 500 then 1 else 0 end) as failed_4xx, '
                .'sum(case when status = ? and status_code >= 500 then 1 else 0 end) as failed_5xx, '
                .'sum(case when status = ? and status_code is null then 1 else 0 end) as failed_no_response, '
                .'sum(case when status = ? and status_code < 400 then 1 else 0 end) as failed_other, '
                .'sum(case when status = ? and response_time_ms is not null then response_time_ms else 0 end) as rt_sum, '
                .'sum(case when status = ? and response_time_ms is not null then 1 else 0 end) as rt_count, '
                .$histogramColumns,
                [$up, $down, $down, $down, $down, $down, $up, $up, ...$histogramBindings]
            )
            ->groupByRaw("monitor_id, coalesce(region, '')")
            ->toBase()
            ->get();

        $date = $day->toDateString();
        $rows = $aggregates->map(fn (object $row) => [
            'id' => (string) Str::uuid(),
            'organization_id' => $organizationId,
            'monitor_id' => $row->monitor_id,
            'date' => $date,
            'region' => (string) $row->region_key,
            'checks' => (int) $row->total,
            'up_checks' => (int) $row->up_count,
            'down_checks' => (int) $row->down_count,
            'failed_4xx' => (int) $row->failed_4xx,
            'failed_5xx' => (int) $row->failed_5xx,
            'failed_no_response' => (int) $row->failed_no_response,
            'failed_other' => (int) $row->failed_other,
            'response_time_sum_ms' => (int) $row->rt_sum,
            'response_time_count' => (int) $row->rt_count,
            'histogram' => json_encode(ResponseHistogram::fromRow($row)),
        ])->all();

        DB::transaction(function () use ($organizationId, $date, $rows): void {
            MonitorDailyStat::query()->forOrganization($organizationId)->where('date', $date)->delete();

            foreach (array_chunk($rows, 500) as $chunk) {
                MonitorDailyStat::query()->insert($chunk);
            }
        });

        return count($rows);
    }
}
