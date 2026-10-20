<?php

namespace Features\Monitoring\GetMonitorChecks\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Pagination\LengthAwarePaginator;

class GetMonitorChecksHandler
{
    public function __invoke(GetMonitorChecks $command): LengthAwarePaginator
    {
        /** @var Monitor $monitor */
        $monitor = Monitor::query()->forOrganization($command->organization->id)->findOrFail($command->monitorId);

        return $monitor->checks()
            ->when($command->status, fn ($query, string $status) => $query->where('status', $status))
            ->latest('checked_at')
            ->paginate(
                perPage: $command->perPage,
                page: $command->page,
            );
    }
}
