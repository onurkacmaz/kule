<?php

namespace Features\StatusPage\SetCustomDomain\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainManager;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SetCustomDomainHandler
{
    public function __construct(
        private readonly CustomDomainManager $domains
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(SetCustomDomain $command): StatusPage
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()->forOrganization($command->organization->id)->findOrFail($command->statusPageId);

        return DB::transaction(fn () => $this->domains->assign($command->organization, $page, $command->domain));
    }
}
