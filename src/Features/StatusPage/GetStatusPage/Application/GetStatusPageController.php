<?php

namespace Features\StatusPage\GetStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class GetStatusPageController
{
    /**
     * Get a status page.
     */
    public function __invoke(string $statusPageId, GetStatusPageHandler $handler): JsonResource
    {
        $page = $handler(
            command: new GetStatusPage(
                organization: TenantContext::getOrganization(),
                statusPageId: $statusPageId,
            )
        );

        return (new StatusPageResource($page))->additional([
            'status' => 'success',
            'message' => __('Status page fetched successfully'),
        ]);
    }
}
