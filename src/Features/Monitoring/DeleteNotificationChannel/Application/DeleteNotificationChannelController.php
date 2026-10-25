<?php

namespace Features\Monitoring\DeleteNotificationChannel\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Notification channels')]
class DeleteNotificationChannelController
{
    /**
     * Delete a notification channel.
     *
     * Monitors that only used this channel fall back to the default channels.
     */
    public function __invoke(string $notificationChannelId, DeleteNotificationChannelHandler $handler): Response
    {
        $handler(
            command: new DeleteNotificationChannel(
                organization: TenantContext::getOrganization(),
                channelId: $notificationChannelId,
            )
        );

        return response()->noContent();
    }
}
