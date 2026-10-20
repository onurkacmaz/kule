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
            ->when($command->status, fn ($query, string $status) => $query->where('status', $status))
            ->when($command->monitorId, fn ($query, string $monitorId) => $query->where('monitor_id', $monitorId))
            ->latest('started_at')
            ->paginate(
                perPage: $command->perPage,
                page: $command->page,
            );
    }
}
