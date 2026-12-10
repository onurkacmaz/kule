<?php

namespace Features\Monitoring\GetMonitors\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Pagination\LengthAwarePaginator;

class GetMonitorsHandler
{
    public function __invoke(GetMonitors $command): LengthAwarePaginator
    {
        $search = $command->search !== null ? trim($command->search) : null;

        return Monitor::query()
            ->forOrganization($command->organization->id)
            ->when($search, function ($query, string $search) {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->where(fn ($query) => $query->whereLike('name', $term)->orWhereLike('url', $term)->orWhereLike('host', $term));
            })
            ->when($command->status, fn ($query, string $status) => $query->where('status', $status))
            ->when($command->type, fn ($query, string $type) => $query->where('type', $type))
            ->when($command->paused !== null, fn ($query) => $query->where('is_paused', $command->paused))
            ->when($command->tag, fn ($query, string $tag) => $query->whereJsonContains('tags', Monitor::normalizeTag($tag)))
            ->when($command->expiringWithin, function ($query, int $days) {
                $until = now()->addDays($days);

                $query->where(fn ($query) => $query->where('certificate_expires_at', '<=', $until)->orWhere('domain_expires_at', '<=', $until));
            })
            ->orderBy('name')
            ->paginate(
                perPage: $command->perPage,
                page: $command->page,
            );
    }
}
