<?php

namespace Features\Monitoring\GetMonitors\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Support\UptimeCalculator;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitorsController
{
    public const int UPTIME_DAYS = 30;

    /**
     * List the organization's monitors.
     *
     * Supports `search` (name or URL), `status`, `type`, `paused`, `tag`,
     * `expiring_within` (days, 1–120: the TLS certificate or domain expires
     * within them or has expired), `page` and `per_page` (max 100). With `include=uptime`, each monitor carries its
     * availability over the last 30 days, per day in the organization's
     * timezone, computed for the whole page at once.
     */
    public function __invoke(GetMonitorsRequest $request, GetMonitorsHandler $handler, UptimeCalculator $calculator): JsonResource
    {
        $organization = TenantContext::getOrganization();
        $monitors = $handler(
            command: new GetMonitors(
                organization: $organization,
                search: $request->validated('search'),
                status: $request->validated('status'),
                type: $request->validated('type'),
                paused: $request->has('paused') ? $request->boolean('paused') : null,
                tag: $request->validated('tag'),
                expiringWithin: $request->has('expiring_within') ? (int) $request->validated('expiring_within') : null,
                page: Pagination::page($request),
                perPage: Pagination::perPage($request),
            )
        );

        $resources = MonitorResource::collection($monitors);

        if ($request->validated('include') === 'uptime') {
            $timezone = (new OrganizationPreferences($organization))->timezone();
            $days = $calculator->dailyFor($resources->collection->map(fn (MonitorResource $item) => $item->resource->id), self::UPTIME_DAYS, $timezone);

            $resources->collection->each(
                fn (MonitorResource $item) => $item->withUptime($this->summary($days[$item->resource->id], $timezone))
            );
        }

        return $resources->additional([
            'status' => 'success',
            'message' => __('Monitors fetched successfully'),
        ]);
    }

    /**
     * @param  list<array{date: string, checks: int, failed: int, uptime_percentage: float|null, avg_response_time_ms: int|null}>  $days
     * @return array{timezone: string, uptime_percentage: float|null, days: list<array{date: string, checks: int, failed: int, uptime_percentage: float|null}>}
     */
    private function summary(array $days, string $timezone): array
    {
        $total = array_sum(array_column($days, 'checks'));
        $failed = array_sum(array_column($days, 'failed'));

        return [
            'timezone' => $timezone,
            'uptime_percentage' => $total > 0 ? round(($total - $failed) / $total * 100, 3) : null,
            'days' => array_map(fn (array $day) => [
                'date' => $day['date'],
                'checks' => $day['checks'],
                'failed' => $day['failed'],
                'uptime_percentage' => $day['uptime_percentage'],
            ], $days),
        ];
    }
}
