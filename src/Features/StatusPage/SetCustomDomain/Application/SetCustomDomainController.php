<?php

namespace Features\StatusPage\SetCustomDomain\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;

#[Group('Status Pages')]
class SetCustomDomainController
{
    /**
     * Set the custom domain of a status page.
     *
     * The page is also served on the domain (a subdomain such as
     * `status.example.com`) once the DNS records listed in
     * `custom_domain.dns_records` are in place: a TXT record proving ownership
     * and a CNAME record pointing the domain at the status pages. The records
     * are checked every few minutes. Needs a plan with custom domains.
     */
    public function __invoke(SetCustomDomainRequest $request, string $statusPageId, SetCustomDomainHandler $handler): JsonResource|JsonResponse
    {
        try {
            $page = $handler(
                command: new SetCustomDomain(
                    organization: TenantContext::getOrganization(),
                    statusPageId: $statusPageId,
                    domain: $request->validated('domain'),
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::fromException($e, 422);
        }

        return (new StatusPageResource($page->load('monitors')))->additional([
            'status' => 'success',
            'message' => __('Custom domain saved successfully'),
        ]);
    }
}
