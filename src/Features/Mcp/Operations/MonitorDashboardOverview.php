<?php

namespace Features\Mcp\Operations;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorStatus;

final class MonitorDashboardOverview
{
    /** @return array<string, mixed> */
    public function __invoke(Organization $organization, User $actor, array $arguments): array
    {
        $groups = Monitor::query()->forOrganization($organization->id)
            ->select(['status', 'is_paused'])
            ->selectRaw('count(*) as aggregate')
            ->groupBy('status', 'is_paused')
            ->toBase()
            ->get();

        $counts = array_fill_keys(array_column(MonitorStatus::cases(), 'value'), 0);
        $paused = 0;

        foreach ($groups as $group) {
            if ((bool) $group->is_paused) {
                $paused += (int) $group->aggregate;
            } elseif (array_key_exists($group->status, $counts)) {
                $counts[$group->status] = (int) $group->aggregate;
            }
        }

        return [
            'data' => [
                'total' => (int) $groups->sum('aggregate'),
                'paused' => $paused,
                ...$counts,
            ],
        ];
    }
}
