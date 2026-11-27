<?php

namespace Features\StatusPage\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The incident query shared by the public history and its Atom representation.
 */
final class StatusPageHistory
{
    /**
     * @return Collection<string, string>
     */
    public static function monitorNames(StatusPage $page): Collection
    {
        return $page->monitors()->withoutOrganization()->withTrashed()->pluck('monitors.name', 'monitors.id');
    }

    /**
     * @param  Collection<string, string>  $monitorNames
     */
    public static function incidents(StatusPage $page, Collection $monitorNames): Builder
    {
        return Incident::query()
            ->withoutOrganization()
            ->whereIn('monitor_id', $monitorNames->keys())
            ->with(['updates' => fn ($query) => $query->withoutOrganization()])
            ->latest('started_at');
    }
}
