<?php

namespace Features\Monitoring\Shared\Support\Reports;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorDailyStat;
use Features\Monitoring\Shared\Support\BrowserRunnerClient;
use Features\Monitoring\Shared\Support\CheckRegions;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Support\Collection;

/**
 * Everything the reports page shows for a range of calendar days, in one
 * pass: availability and response times from the daily stats, downtime and
 * incident figures from the incidents (loaded once, grouped here).
 *
 * Days are calendar days of the organization's timezone. A range that ends
 * today ends now: today's figures are the day so far.
 */
class ReportBuilder
{
    public const int MAX_DAYS = 366;

    /** Business hours for "after hours" acknowledgements: Monday to Friday, 09:00 to 18:00 local. */
    private const int DAY_STARTS = 9;

    private const int DAY_ENDS = 18;

    /**
     * @return array<string, mixed>
     */
    public function build(Organization $organization, CarbonImmutable $from, CarbonImmutable $to, ?string $tag = null, bool $compare = true, ?string $monitorId = null): array
    {
        $timezone = (new OrganizationPreferences($organization))->timezone();
        $retention = (new MonitoringLimits($organization))->checkRetentionDaysToKeep();
        $now = CarbonImmutable::now();

        $current = Period::of($from, $to, $timezone, $now);
        $previous = $compare ? $current->previous() : null;
        $loadFrom = $previous ?? $current;

        $allMonitors = Monitor::query()
            ->forOrganization($organization->id)
            ->withTrashed()
            ->where('created_at', '<', $current->end)
            ->where(fn ($query) => $query->whereNull('deleted_at')->orWhere('deleted_at', '>=', $loadFrom->start))
            ->orderBy('name')
            ->get();

        $tags = $allMonitors->whereNull('deleted_at')->flatMap(fn (Monitor $monitor) => $monitor->tags ?? [])->unique()->sort()->values()->all();
        $monitors = match (true) {
            $monitorId !== null => $allMonitors->where('id', $monitorId)->values(),
            $tag !== null => $allMonitors->filter(fn (Monitor $monitor) => in_array($tag, $monitor->tags ?? [], true))->values(),
            default => $allMonitors,
        };
        $ids = $monitors->pluck('id')->all();

        /** @var Collection<int, MonitorDailyStat> $stats */
        $stats = $ids === [] ? collect() : MonitorDailyStat::query()
            ->forOrganization($organization->id)
            ->whereIn('monitor_id', $ids)
            ->where('date', '>=', $loadFrom->firstDate())
            ->where('date', '<=', $current->lastDate())
            ->get();

        /** @var Collection<int, Incident> $incidents */
        $incidents = $ids === [] ? collect() : Incident::query()
            ->withoutOrganization()
            ->with('acknowledger:id,name')
            ->whereIn('monitor_id', $ids)
            ->where('started_at', '<', $current->end)
            ->where(fn ($query) => $query->whereNull('resolved_at')->orWhere('resolved_at', '>', $loadFrom->start))
            ->get();

        $statsByDate = $stats->groupBy('date');
        $statsByMonitor = $stats->filter(fn (MonitorDailyStat $stat) => $current->contains($stat->date))->groupBy('monitor_id');
        $incidentsByMonitor = $incidents->groupBy('monitor_id');
        $startedNow = $incidents->filter(fn (Incident $incident) => $current->started($incident))->values();

        return [
            'range' => [
                'from' => $current->firstDate(),
                'to' => $current->lastDate(),
                'days' => count($current->dates),
                'timezone' => $timezone,
                'retention_days' => $retention < 0 ? null : $retention,
                'data_from' => $ids === [] ? null : MonitorDailyStat::query()->forOrganization($organization->id)->whereIn('monitor_id', $ids)->min('date'),
            ],
            'previous' => $previous === null ? null : ['from' => $previous->firstDate(), 'to' => $previous->lastDate()],
            'filters' => [
                'tag' => $tag,
                'tags' => $tags,
                'monitor' => $monitorId === null ? null : $this->monitorFilter($organization, $monitorId),
            ],
            'totals' => $this->totals($monitors->count(), $current, $statsByDate, $incidents),
            'previous_totals' => $previous === null ? null : $this->totals(
                $allMonitors->filter(fn (Monitor $monitor) => in_array($monitor->id, $ids, true) && $monitor->created_at->lessThan($previous->end))->count(),
                $previous,
                $statsByDate,
                $incidents,
            ),
            'daily' => $this->daily($current, $statsByDate, $incidents),
            'maintenance' => $this->maintenance($organization, $current, $monitorId),
            'error_budgets' => $this->errorBudgets($monitors, $current, $incidentsByMonitor),
            'heatmap' => $this->heatmap($startedNow, $timezone),
            'causes' => $this->causes($startedNow),
            'noisiest' => $this->noisiest($monitors, $current, $incidentsByMonitor),
            'responders' => $this->responders($startedNow, $timezone),
            'regions' => $this->regions($statsByMonitor->flatten(1)),
            'monitors' => $this->monitorRows($monitors, $current, $statsByMonitor, $incidentsByMonitor),
            'pdf_available' => BrowserRunnerClient::available(),
        ];
    }

    /**
     * @param  Collection<string, Collection<int, MonitorDailyStat>>  $statsByDate
     * @param  Collection<int, Incident>  $incidents
     * @return array<string, mixed>
     */
    private function totals(int $monitors, Period $period, Collection $statsByDate, Collection $incidents): array
    {
        $stats = collect($period->dates)->flatMap(fn (string $date) => $statsByDate[$date] ?? []);
        $histogram = self::histogram($stats);
        $started = $incidents->filter(fn (Incident $incident) => $period->started($incident));
        $acknowledged = $started->whereNotNull('acknowledged_at');

        return [
            'monitors' => $monitors,
            'checks' => (int) $stats->sum('checks'),
            'uptime_percentage' => self::uptime((int) $stats->sum('up_checks'), (int) $stats->sum('down_checks')),
            'incidents' => $started->count(),
            'downtime_seconds' => $incidents->sum(fn (Incident $incident) => $period->overlap($incident)),
            'mtta_seconds' => self::meanSeconds($acknowledged, 'acknowledged_at'),
            'mttr_seconds' => self::meanSeconds($started->whereNotNull('resolved_at'), 'resolved_at'),
            'acknowledged_percentage' => $started->isEmpty() ? null : round($acknowledged->count() / $started->count() * 100, 1),
            'p95_ms' => ResponseHistogram::percentile($histogram, 95),
        ];
    }

    /**
     * @param  Collection<string, Collection<int, MonitorDailyStat>>  $statsByDate
     * @param  Collection<int, Incident>  $incidents
     * @return list<array<string, mixed>>
     */
    private function daily(Period $period, Collection $statsByDate, Collection $incidents): array
    {
        return array_map(function (string $date) use ($period, $statsByDate, $incidents) {
            $day = $period->day($date);
            $stats = collect($statsByDate[$date] ?? []);
            $histogram = self::histogram($stats);

            return [
                'date' => $date,
                'checks' => (int) $stats->sum('checks'),
                'failed' => (int) $stats->sum('down_checks'),
                'uptime_percentage' => self::uptime((int) $stats->sum('up_checks'), (int) $stats->sum('down_checks')),
                'incidents' => $incidents->filter(fn (Incident $incident) => $day->started($incident))->count(),
                'downtime_seconds' => $incidents->sum(fn (Incident $incident) => $day->overlap($incident)),
                ...ResponseHistogram::summary($histogram),
                'failures' => [
                    'http_5xx' => (int) $stats->sum('failed_5xx'),
                    'http_4xx' => (int) $stats->sum('failed_4xx'),
                    'no_response' => (int) $stats->sum('failed_no_response'),
                    'other' => (int) $stats->sum('failed_other'),
                ],
            ];
        }, $period->dates);
    }

    /**
     * @return list<array{id: string, title: string, starts_at: string, ends_at: string}>
     */
    private function maintenance(Organization $organization, Period $period, ?string $monitorId): array
    {
        return MaintenanceWindow::query()
            ->forOrganization($organization->id)
            // A monitor's report shows only the windows that covered it.
            ->when($monitorId !== null, fn ($query) => $query->whereHas('monitors', fn ($monitors) => $monitors->whereKey($monitorId)))
            ->where('starts_at', '<', $period->end)
            ->where('ends_at', '>', $period->start)
            ->orderBy('starts_at')
            ->get()
            ->map(fn (MaintenanceWindow $window) => [
                'id' => $window->id,
                'title' => $window->title,
                'starts_at' => $window->starts_at->toIso8601String(),
                'ends_at' => $window->ends_at->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * The monitor a report is narrowed to, even when it was deleted or created after the range.
     *
     * @return array{id: string, name: string}
     */
    private function monitorFilter(Organization $organization, string $monitorId): array
    {
        $monitor = Monitor::query()->forOrganization($organization->id)->withTrashed()->findOrFail($monitorId, ['id', 'name']);

        return ['id' => $monitor->id, 'name' => $monitor->name];
    }

    /**
     * The error budget of each monitor with an SLO over the whole range, and
     * what was left of it at the end of each day.
     *
     * @param  Collection<int, Monitor>  $monitors
     * @param  Collection<string, Collection<int, Incident>>  $incidentsByMonitor
     * @return list<array<string, mixed>>
     */
    private function errorBudgets(Collection $monitors, Period $period, Collection $incidentsByMonitor): array
    {
        // A deleted monitor's budget is nothing left to act on, and its page is gone.
        return $monitors->whereNull('deleted_at')->whereNotNull('slo_target')->map(function (Monitor $monitor) use ($period, $incidentsByMonitor) {
            $target = (float) $monitor->slo_target;
            $incidents = collect($incidentsByMonitor[$monitor->id] ?? []);
            // The elapsed range, as `met` reads it: a range reaching today stops at now.
            $allowed = (int) round($period->seconds() * (100 - $target) / 100);
            $spent = 0;
            $burn = [];

            foreach ($period->dates as $date) {
                $day = $period->day($date);
                $spent += $incidents->sum(fn (Incident $incident) => $day->overlap($incident));
                $burn[] = ['date' => $date, 'remaining_seconds' => $allowed - $spent];
            }

            return [
                'monitor_id' => $monitor->id,
                'name' => $monitor->name,
                'target' => $target,
                'allowed_seconds' => $allowed,
                'downtime_seconds' => $spent,
                'remaining_seconds' => $allowed - $spent,
                'used_percentage' => $allowed > 0 ? round($spent / $allowed * 100, 1) : ($spent > 0 ? 100.0 : 0.0),
                'met' => (100 - $spent / max(1, $period->seconds()) * 100) >= $target,
                'burn' => $burn,
            ];
        })->values()->all();
    }

    /**
     * Incidents by local weekday (Monday first) and hour of the day.
     *
     * @param  Collection<int, Incident>  $incidents
     * @return list<list<int>>
     */
    private function heatmap(Collection $incidents, string $timezone): array
    {
        $grid = array_fill(0, 7, array_fill(0, 24, 0));

        foreach ($incidents as $incident) {
            $local = $incident->started_at->copy()->setTimezone($timezone);
            $grid[$local->dayOfWeekIso - 1][$local->hour]++;
        }

        return $grid;
    }

    /**
     * @param  Collection<int, Incident>  $incidents
     * @return list<array{category: string, incidents: int}>
     */
    private function causes(Collection $incidents): array
    {
        return $incidents
            ->countBy(fn (Incident $incident) => FailureClassifier::classify($incident->cause))
            ->sortDesc()
            ->map(fn (int $count, string $category) => ['category' => $category, 'incidents' => $count])
            ->values()
            ->all();
    }

    /**
     * The monitors with the most incidents, then the most downtime, deleted ones left out.
     *
     * @param  Collection<int, Monitor>  $monitors
     * @param  Collection<string, Collection<int, Incident>>  $incidentsByMonitor
     * @return list<array{monitor_id: string, name: string, incidents: int, downtime_seconds: int}>
     */
    private function noisiest(Collection $monitors, Period $period, Collection $incidentsByMonitor): array
    {
        // Each row links to its monitor: a deleted one stays in the totals, not here.
        return $monitors
            ->whereNull('deleted_at')
            ->map(function (Monitor $monitor) use ($period, $incidentsByMonitor) {
                $incidents = collect($incidentsByMonitor[$monitor->id] ?? []);

                return [
                    'monitor_id' => $monitor->id,
                    'name' => $monitor->name,
                    'incidents' => $incidents->filter(fn (Incident $incident) => $period->started($incident))->count(),
                    'downtime_seconds' => (int) $incidents->sum(fn (Incident $incident) => $period->overlap($incident)),
                ];
            })
            ->filter(fn (array $row) => $row['incidents'] > 0)
            ->sort(fn (array $a, array $b) => [$b['incidents'], $b['downtime_seconds']] <=> [$a['incidents'], $a['downtime_seconds']])
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * Who acknowledged the incidents, how fast, and how many outside
     * business hours.
     *
     * @param  Collection<int, Incident>  $incidents
     * @return list<array<string, mixed>>
     */
    private function responders(Collection $incidents, string $timezone): array
    {
        return $incidents
            ->whereNotNull('acknowledged_by')
            ->whereNotNull('acknowledged_at')
            ->groupBy('acknowledged_by')
            ->map(function (Collection $acknowledged, string $userId) use ($timezone) {
                return [
                    'user_id' => $userId,
                    'name' => $acknowledged->first()->acknowledger?->name,
                    'acknowledged' => $acknowledged->count(),
                    'after_hours' => $acknowledged->filter(function (Incident $incident) use ($timezone) {
                        $local = $incident->acknowledged_at->copy()->setTimezone($timezone);

                        return $local->isWeekend() || $local->hour < self::DAY_STARTS || $local->hour >= self::DAY_ENDS;
                    })->count(),
                    'mtta_seconds' => self::meanSeconds($acknowledged, 'acknowledged_at'),
                ];
            })
            ->sortByDesc('acknowledged')
            ->values()
            ->all();
    }

    /**
     * Availability and p95 per check region; empty when checks come from one.
     *
     * @param  Collection<int, MonitorDailyStat>  $stats
     * @return list<array<string, mixed>>
     */
    private function regions(Collection $stats): array
    {
        $byRegion = $stats->filter(fn (MonitorDailyStat $stat) => $stat->region !== '')->groupBy('region');

        if ($byRegion->count() < 2) {
            return [];
        }

        $names = CheckRegions::all();

        return $byRegion->map(fn (Collection $rows, string $region) => [
            'region' => $region,
            'name' => $names[$region] ?? $region,
            'checks' => (int) $rows->sum('checks'),
            'uptime_percentage' => self::uptime((int) $rows->sum('up_checks'), (int) $rows->sum('down_checks')),
            'p95_ms' => ResponseHistogram::percentile(self::histogram($rows), 95),
        ])->sortBy('region')->values()->all();
    }

    /**
     * @param  Collection<int, Monitor>  $monitors
     * @param  Collection<string, Collection<int, MonitorDailyStat>>  $statsByMonitor
     * @param  Collection<string, Collection<int, Incident>>  $incidentsByMonitor
     * @return list<array<string, mixed>>
     */
    private function monitorRows(Collection $monitors, Period $period, Collection $statsByMonitor, Collection $incidentsByMonitor): array
    {
        return $monitors->map(function (Monitor $monitor) use ($period, $statsByMonitor, $incidentsByMonitor) {
            $stats = collect($statsByMonitor[$monitor->id] ?? []);
            $byDate = $stats->groupBy('date');
            $incidents = collect($incidentsByMonitor[$monitor->id] ?? []);
            $started = $incidents->filter(fn (Incident $incident) => $period->started($incident));
            $downtime = (int) $incidents->sum(fn (Incident $incident) => $period->overlap($incident));
            $target = $monitor->slo_target === null ? null : (float) $monitor->slo_target;
            $responseCount = (int) $stats->sum('response_time_count');

            return [
                'monitor_id' => $monitor->id,
                'name' => $monitor->name,
                'target' => $monitor->target(),
                'deleted' => $monitor->deleted_at !== null,
                'uptime_percentage' => self::uptime((int) $stats->sum('up_checks'), (int) $stats->sum('down_checks')),
                'checks' => (int) $stats->sum('checks'),
                'failed_checks' => (int) $stats->sum('down_checks'),
                'avg_response_time_ms' => $responseCount > 0 ? (int) round($stats->sum('response_time_sum_ms') / $responseCount) : null,
                'p95_ms' => ResponseHistogram::percentile(self::histogram($stats), 95),
                'incidents' => $started->count(),
                'downtime_seconds' => $downtime,
                'mtta_seconds' => self::meanSeconds($started->whereNotNull('acknowledged_at'), 'acknowledged_at'),
                'mttr_seconds' => self::meanSeconds($started->whereNotNull('resolved_at'), 'resolved_at'),
                'slo_target' => $target,
                'slo_met' => $target === null ? null : (100 - $downtime / max(1, $period->seconds()) * 100) >= $target,
                'daily' => array_map(function (string $date) use ($byDate) {
                    $day = collect($byDate[$date] ?? []);

                    return self::uptime((int) $day->sum('up_checks'), (int) $day->sum('down_checks'));
                }, $period->dates),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, MonitorDailyStat>  $stats
     * @return list<int>
     */
    private static function histogram(Collection $stats): array
    {
        return $stats->reduce(fn (?array $sum, MonitorDailyStat $stat) => ResponseHistogram::merge($sum, $stat->histogram), null) ?? ResponseHistogram::empty();
    }

    private static function uptime(int $up, int $down): ?float
    {
        return $up + $down > 0 ? round($up / ($up + $down) * 100, 3) : null;
    }

    /**
     * Mean seconds from the start of the incidents to the given moment.
     *
     * @param  Collection<int, Incident>  $incidents
     */
    private static function meanSeconds(Collection $incidents, string $attribute): ?int
    {
        if ($incidents->isEmpty()) {
            return null;
        }

        return (int) round($incidents->avg(fn (Incident $incident) => max(0, $incident->{$attribute}->getTimestamp() - $incident->started_at->getTimestamp())));
    }
}
