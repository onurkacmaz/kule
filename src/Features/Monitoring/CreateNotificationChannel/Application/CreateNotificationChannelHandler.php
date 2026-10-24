<?php

namespace Features\Monitoring\CreateNotificationChannel\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Support\NotificationChannelEditor;
use InvalidArgumentException;

class CreateNotificationChannelHandler
{
    public function __construct(
        private readonly NotificationChannelEditor $editor
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(CreateNotificationChannel $command): NotificationChannel
    {
        return $this->editor->create($command->organization, $command->creator, $command->type, $command->attributes);
    }
}
