<?php

namespace Features\Monitoring\GetIncidents\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Illuminate\Pagination\LengthAwarePaginator;

class GetIncidentsHandler
{
    public function __invoke(GetIncidents $command): LengthAwarePaginator
    {
        return Incident::query()
            ->forOrganization($command->organization->id)
            ->with('monitor')
            // The relation keeps deleted monitors so the history can name them; the list hides them by default.
            ->unless($command->includeDeleted, fn ($query) => $query->whereHas('monitor', fn ($monitor) => $monitor->withoutTrashed()))
            ->when($command->status, fn ($query, string $status) => $query->where('status', $status))
            ->when($command->monitorId, fn ($query, string $monitorId) => $query->where('monitor_id', $monitorId))
            ->latest('started_at')
            ->paginate(
                perPage: $command->perPage,
                page: $command->page,
            );
    }
}
