<?php

namespace Features\StatusPage\DeleteStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;
use Illuminate\Support\Facades\DB;

class DeleteStatusPageHandler
{
    public function __construct(
        private readonly CustomDomainManager $domains
    ) {}

    public function __invoke(DeleteStatusPage $command): void
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()->forOrganization($command->organization->id)->findOrFail($command->statusPageId);

        DB::transaction(function () use ($page): void {
            // The domain is freed for whoever proves to own it next.
            $this->domains->remove($page);
            $page->delete();
        });
    }
}
