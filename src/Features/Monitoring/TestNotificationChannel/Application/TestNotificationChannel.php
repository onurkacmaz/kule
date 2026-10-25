<?php

namespace Features\Monitoring\TestNotificationChannel\Application;

use App\Models\Organization;

class TestNotificationChannel
{
    public function __construct(
        public Organization $organization,
        public string $channelId,
    ) {}
}
