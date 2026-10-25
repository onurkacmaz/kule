<?php

namespace Features\Monitoring\CreateNotificationChannel\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Shared\Enums\NotificationChannelType;

class CreateNotificationChannel
{
    public function __construct(
        public Organization $organization,
        public User $creator,
        public NotificationChannelType $type,
        public array $attributes,
    ) {}
}
