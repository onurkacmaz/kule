<?php

namespace Features\Monitoring\UpdateNotificationChannel\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Support\NotificationChannelEditor;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class UpdateNotificationChannelHandler
{
    public function __construct(
        private readonly NotificationChannelEditor $editor
    ) {}

    /**
     * @throws InvalidArgumentException|ValidationException
     */
    public function __invoke(UpdateNotificationChannel $command): NotificationChannel
    {
        /** @var NotificationChannel $channel */
        $channel = NotificationChannel::query()->forOrganization($command->organization->id)->findOrFail($command->channelId);

        return $this->editor->update($command->organization, $channel, $command->data)->loadCount('monitors');
    }
}
