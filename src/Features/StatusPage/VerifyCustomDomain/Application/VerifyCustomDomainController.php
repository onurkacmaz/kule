<?php

namespace Features\StatusPage\VerifyCustomDomain\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class VerifyCustomDomainController
{
    /**
     * Check the DNS records of a status page's custom domain now.
     *
     * The answer has the domain's new `custom_domain.status`, and its `error`
     * says what is still missing. A failed domain is tried again. `404` when
     * the page has no custom domain.
     */
    public function __invoke(string $statusPageId, VerifyCustomDomainHandler $handler): JsonResource
    {
        $page = $handler(
            command: new VerifyCustomDomain(
                organization: TenantContext::getOrganization(),
                statusPageId: $statusPageId,
            )
        );

        return (new StatusPageResource($page->load('monitors')))->additional([
            'status' => 'success',
            'message' => __('Custom domain checked'),
        ]);
    }
}
