<?php

namespace Features\StatusPage\DeleteStatusPageSubscriber\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class DeleteStatusPageSubscriberController
{
    /**
     * Remove a subscriber of a status page.
     */
    public function __invoke(string $statusPageId, string $subscriberId): Response
    {
        $page = StatusPage::query()->forOrganization(TenantContext::getOrganizationId())->findOrFail($statusPageId);
        $page->subscribers()->findOrFail($subscriberId)->delete();

        return response()->noContent();
    }
}
