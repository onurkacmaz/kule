<?php

namespace Features\StatusPage\DeleteStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class DeleteStatusPageController
{
    /**
     * Delete a status page.
     *
     * Its public address stops working; the slug stays reserved.
     */
    public function __invoke(string $statusPageId, DeleteStatusPageHandler $handler): Response
    {
        $handler(
            command: new DeleteStatusPage(
                organization: TenantContext::getOrganization(),
                statusPageId: $statusPageId,
            )
        );

        return response()->noContent();
    }
}
