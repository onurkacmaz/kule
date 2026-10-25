<?php

namespace Features\Monitoring\DeleteNotificationChannel\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;

class DeleteNotificationChannelHandler
{
    public function __invoke(DeleteNotificationChannel $command): void
    {
        NotificationChannel::query()->forOrganization($command->organization->id)->findOrFail($command->channelId)->delete();
    }
}
