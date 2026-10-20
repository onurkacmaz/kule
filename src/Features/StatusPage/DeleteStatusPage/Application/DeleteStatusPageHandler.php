<?php

namespace Features\StatusPage\DeleteStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;

class DeleteStatusPageHandler
{
    public function __invoke(DeleteStatusPage $command): void
    {
        StatusPage::query()->forOrganization($command->organization->id)->findOrFail($command->statusPageId)->delete();
    }
}
