<?php

namespace Features\Monitoring\DeletePushSubscription\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Push')]
class DeletePushSubscriptionController
{
    /**
     * Delete a push subscription, e.g. when the browser revoked the permission.
     */
    public function __invoke(string $pushSubscription, DeletePushSubscriptionHandler $handler): Response
    {
        $handler(
            command: new DeletePushSubscription(
                organization: TenantContext::getOrganization(),
                user: TenantContext::getUser(),
                subscriptionId: $pushSubscription,
            )
        );

        return response()->noContent();
    }
}
