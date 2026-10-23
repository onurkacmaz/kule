<?php

namespace Features\StatusPage\RemoveCustomDomain\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class RemoveCustomDomainController
{
    /**
     * Remove the custom domain of a status page.
     *
     * Allowed on every plan. The page stays available at its own address.
     */
    public function __invoke(string $statusPageId, RemoveCustomDomainHandler $handler): JsonResource
    {
        $page = $handler(
            command: new RemoveCustomDomain(
                organization: TenantContext::getOrganization(),
                statusPageId: $statusPageId,
            )
        );

        return (new StatusPageResource($page->load('monitors')))->additional([
            'status' => 'success',
            'message' => __('Custom domain removed successfully'),
        ]);
    }
}
