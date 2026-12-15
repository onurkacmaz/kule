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
            ->when($search, function ($query, string $search) use ($command) {
                $term = '%'.addcslashes($search, '%_\\').'%';

                $query->where(function ($query) use ($command, $term): void {
                    $query->whereLike('name', $term);

                    if ($command->searchTargets) {
                        $query->orWhereLike('url', $term)->orWhereLike('host', $term);
                    }
                });
            })
            ->when($command->status, fn ($query, string $status) => $query->where('status', $status))
            ->when($command->type, fn ($query, string $type) => $query->where('type', $type))
            ->when($command->paused !== null, fn ($query) => $query->where('is_paused', $command->paused))
            ->when($command->tag, fn ($query, string $tag) => $query->whereJsonContains('tags', Monitor::normalizeTag($tag)))
            ->when($command->expiringWithin, function ($query, int $days) {
                // days_left rounds down, so "within N days" runs until N + 1 whole days from now.
                $until = now()->addDays($days + 1);

                $query->where(fn ($query) => $query->where('certificate_expires_at', '<', $until)->orWhere('domain_expires_at', '<', $until))
                    // Soonest first, so the first page holds the most urgent. A CASE, not LEAST: SQLite's MIN() returns NULL when either is.
                    ->orderByRaw('CASE WHEN domain_expires_at IS NULL OR certificate_expires_at < domain_expires_at THEN certificate_expires_at ELSE domain_expires_at END');
            })
            ->orderBy('name')
            ->paginate(
                perPage: $command->perPage,
                page: $command->page,
            );
    }
}
