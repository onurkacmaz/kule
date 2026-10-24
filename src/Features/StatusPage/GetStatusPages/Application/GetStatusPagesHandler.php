<?php

namespace Features\StatusPage\GetStatusPages\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Pagination\LengthAwarePaginator;

class GetStatusPagesHandler
{
    public function __invoke(GetStatusPages $command): LengthAwarePaginator
    {
        return StatusPage::query()
            ->forOrganization($command->organization->id)
            ->with('monitors')->withCount('subscribers')
            ->orderBy('title')
            ->paginate(
                perPage: $command->perPage,
                page: $command->page,
            );
    }
}
