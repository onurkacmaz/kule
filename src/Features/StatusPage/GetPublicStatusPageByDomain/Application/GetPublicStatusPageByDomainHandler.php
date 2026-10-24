<?php

namespace Features\StatusPage\GetPublicStatusPageByDomain\Application;

use App\Models\Organization;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainName;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Features\StatusPage\Shared\Support\StatusPageCache;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class GetPublicStatusPageByDomainHandler
{
    public function __construct(
        private readonly PublicStatusPageBuilder $builder
    ) {}

    public function __invoke(GetPublicStatusPageByDomain $command): array
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()
            ->withoutOrganization()
            ->where('custom_domain', CustomDomainName::normalize($command->domain))
            ->where('custom_domain_status', CustomDomainStatus::ACTIVE->value)
            ->where('is_public', true)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->firstOrFail();

        // The domain stops serving the page as soon as the plan loses the feature.
        $organization = Organization::query()->findOrFail($page->organization_id);

        if (! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_STATUS_PAGE_CUSTOM_DOMAIN)) {
            throw (new ModelNotFoundException)->setModel(StatusPage::class);
        }

        PublicStatusPageAccess::ensureAllowed($page, $command->token);

        return StatusPageCache::remember($page, fn () => $this->builder->build($page));
    }
}
