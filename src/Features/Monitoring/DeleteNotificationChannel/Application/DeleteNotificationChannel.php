<?php

namespace Features\Monitoring\DeleteNotificationChannel\Application;

use App\Models\Organization;

class DeleteNotificationChannel
{
    public function __construct(
        public Organization $organization,
        public string $channelId,
    ) {}
}
