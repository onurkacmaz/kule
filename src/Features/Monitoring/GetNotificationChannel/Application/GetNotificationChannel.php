<?php

namespace Features\Monitoring\GetNotificationChannel\Application;

use App\Models\Organization;

class GetNotificationChannel
{
    public function __construct(
        public Organization $organization,
        public string $channelId,
    ) {}
}
