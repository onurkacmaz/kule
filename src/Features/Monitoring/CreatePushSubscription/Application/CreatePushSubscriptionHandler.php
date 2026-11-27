<?php

namespace Features\Monitoring\CreatePushSubscription\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\PushSubscription;
use Features\Monitoring\Shared\Support\WebPushClient;
use Illuminate\Validation\ValidationException;

class CreatePushSubscriptionHandler
{
    public function __construct(
        private readonly WebPushClient $webPush,
    ) {}

    /**
     * Stores the push subscription of the current user, so the server can
     * send it native notifications later. A device that re-subscribes keeps
     * one subscription per endpoint, and push stays refused while the server
     * has no web push key pair.
     *
     * @throws ValidationException
     */
    public function __invoke(CreatePushSubscription $command): PushSubscription
    {
        if (! $this->webPush->enabled()) {
            throw ValidationException::withMessages([
                'endpoint' => __('Web push is not configured on this server.'),
            ]);
        }

        $endpoint = $command->endpoint;

        /** @var PushSubscription|null $subscription */
        $subscription = PushSubscription::query()
            ->forOrganization($command->organization->id)
            ->where('endpoint_hash', PushSubscription::hashEndpoint($endpoint))
            ->first();

        // The endpoint is the device: when the browser re-registers, the
        // subscription is refreshed for whoever subscribed last rather than
        // duplicated.
        if ($subscription) {
            $subscription->forceFill([
                'user_id' => $command->user->id,
                'p256dh' => $command->p256dh,
                'auth' => $command->auth,
                'user_agent' => $this->userAgent(),
            ])->saveQuietly();

            return $subscription->fresh();
        }

        /** @var PushSubscription $subscription */
        return PushSubscription::query()
            ->forOrganization($command->organization->id)
            ->create([
                'user_id' => $command->user->id,
                'organization_id' => $command->organization->id,
                'endpoint' => $endpoint,
                'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
                'p256dh' => $command->p256dh,
                'auth' => $command->auth,
                'user_agent' => $this->userAgent(),
            ]);
    }

    /**
     * The user agent of the browser that asked to subscribe, so a device can
     * be recognized later.
     */
    private function userAgent(): ?string
    {
        return request()->userAgent();
    }
}
