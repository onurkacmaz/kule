<?php

namespace Features\Monitoring\GetNotificationChannel\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;

class GetNotificationChannelHandler
{
    public function __invoke(GetNotificationChannel $command): NotificationChannel
    {
        /** @var NotificationChannel */
        return NotificationChannel::query()
            ->forOrganization($command->organization->id)
            ->withCount('monitors')
            ->findOrFail($command->channelId);
    }
}
