<?php

namespace Features\StatusPage\VerifyCustomDomain\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;

class VerifyCustomDomainHandler
{
    public function __construct(
        private readonly CustomDomainManager $domains
    ) {}

    public function __invoke(VerifyCustomDomain $command): StatusPage
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()
            ->forOrganization($command->organization->id)
            ->whereNotNull('custom_domain')
            ->findOrFail($command->statusPageId);

        return $this->domains->check($page);
    }
}
