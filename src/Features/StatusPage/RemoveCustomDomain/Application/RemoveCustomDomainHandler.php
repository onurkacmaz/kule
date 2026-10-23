<?php

namespace Features\StatusPage\RemoveCustomDomain\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;
use Illuminate\Support\Facades\DB;

class RemoveCustomDomainHandler
{
    public function __construct(
        private readonly CustomDomainManager $domains
    ) {}

    public function __invoke(RemoveCustomDomain $command): StatusPage
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()->forOrganization($command->organization->id)->findOrFail($command->statusPageId);

        return DB::transaction(fn () => $this->domains->remove($page));
    }
}
