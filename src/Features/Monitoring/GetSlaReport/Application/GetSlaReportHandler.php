<?php

namespace Features\Monitoring\GetSlaReport\Application;

use App\Models\Organization;
use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\SloCalculator;
use Features\Monitoring\Shared\Support\UptimeCalculator;

final readonly class GetSlaReportHandler
{
    public function __construct(
        private UptimeCalculator $uptime,
        private SloCalculator $slo,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(Organization $organization, ?string $month = null): array
    {
        $timezone = (new OrganizationPreferences($organization))->timezone();
        $start = CarbonImmutable::createFromFormat('Y-m-d H:i:s', ($month ?? now($timezone)->format('Y-m')).'-01 00:00:00', $timezone);
        $end = $start->endOfMonth();
        $to = $end->min(now());

        $monitors = Monitor::query()
            ->forOrganization($organization->id)
            ->withTrashed()
            ->where('created_at', '<=', $end)
            ->where(fn ($query) => $query->whereNull('deleted_at')->orWhere('deleted_at', '>=', $start))
            ->orderBy('name')
            ->get();

        $rows = $monitors->map(function (Monitor $monitor) use ($start, $to) {
            $stats = $this->uptime->stats($monitor, $start->utc(), $to->utc());
            $incidents = Incident::query()->withoutOrganization()->where('monitor_id', $monitor->id)
                ->whereBetween('started_at', [$start->utc(), $to->utc()])->get(['started_at', 'resolved_at']);
            $resolved = $incidents->whereNotNull('resolved_at');
            $downtime = $this->slo->downtimeSeconds($monitor, $start->utc(), $to->utc());
            $target = $monitor->slo_target === null ? null : (float) $monitor->slo_target;
            $period = max(1, $start->diffInSeconds($to));

            return [
                'monitor_id' => $monitor->id,
                'name' => $monitor->name,
                'target' => $monitor->target(),
                'uptime_percentage' => $stats['uptime_percentage'],
                'checks' => $stats['checks'],
                'failed_checks' => $stats['failed'],
                'avg_response_time_ms' => $stats['avg_response_time_ms'],
                'incidents' => $incidents->count(),
                'downtime_seconds' => $downtime,
                'mttr_seconds' => $resolved->isEmpty() ? null : (int) round($resolved->avg(fn ($incident) => $incident->started_at->diffInSeconds($incident->resolved_at))),
                'slo_target' => $target,
                'slo_met' => $target === null ? null : (100 - $downtime / $period * 100) >= $target,
            ];
        })->values();

        return [
            'month' => $start->format('Y-m'),
            'timezone' => $timezone,
            'from' => $start->toIso8601String(),
            'to' => $to->toIso8601String(),
            'totals' => [
                'monitors' => $rows->count(),
                'incidents' => $rows->sum('incidents'),
                'downtime_seconds' => $rows->sum('downtime_seconds'),
                'uptime_percentage' => $rows->sum('checks') > 0
                    ? round(($rows->sum('checks') - $rows->sum('failed_checks')) / $rows->sum('checks') * 100, 3)
                    : null,
            ],
            'monitors' => $rows->all(),
        ];
    }
}
