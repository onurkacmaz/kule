<?php

namespace Features\StatusPage\GetStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;

class GetStatusPageHandler
{
    public function __invoke(GetStatusPage $command): StatusPage
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()
            ->forOrganization($command->organization->id)
            ->with('monitors')->withCount('subscribers')
            ->findOrFail($command->statusPageId);

        return $page;
    }
}
