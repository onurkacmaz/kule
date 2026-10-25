<?php

namespace Features\Monitoring\GetNotificationChannel\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\NotificationChannelResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Notification channels')]
class GetNotificationChannelController
{
    /**
     * Get a notification channel, with its credentials masked.
     */
    public function __invoke(string $notificationChannelId, GetNotificationChannelHandler $handler): JsonResource
    {
        $channel = $handler(
            command: new GetNotificationChannel(
                organization: TenantContext::getOrganization(),
                channelId: $notificationChannelId,
            )
        );

        return (new NotificationChannelResource($channel))->additional([
            'status' => 'success',
            'message' => __('Notification channel fetched successfully'),
        ]);
    }
}
