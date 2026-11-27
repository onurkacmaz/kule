<?php

namespace Features\Monitoring\CreatePushSubscription\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\CreatePushSubscription\Application\CreatePushSubscription;
use Features\Monitoring\CreatePushSubscription\Application\CreatePushSubscriptionHandler;
use Features\Monitoring\CreatePushSubscription\Application\CreatePushSubscriptionRequest;
use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Push')]
class CreatePushSubscriptionController
{
    /**
     * Store the push subscription of the current user, so the server can send
     * it native notifications later.
     */
    public function __invoke(CreatePushSubscriptionRequest $request, CreatePushSubscriptionHandler $handler): JsonResponse|Response
    {
        $subscription = $handler(
            command: new CreatePushSubscription(
                organization: TenantContext::getOrganization(),
                user: $request->user(),
                endpoint: (string) $request->validated('endpoint'),
                p256dh: (string) $request->validated('keys')['p256dh'],
                auth: (string) $request->validated('keys')['auth'],
            )
        );

        return response()->json([
            'data' => $subscription,
            'status' => 'success',
            'message' => __('Push subscription created successfully'),
        ])->setStatusCode($subscription->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }
}
