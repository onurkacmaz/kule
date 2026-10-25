<?php

namespace Features\Monitoring\UpdateNotificationChannel\Application;

use App\Models\Organization;

class UpdateNotificationChannel
{
    public function __construct(
        public Organization $organization,
        public string $channelId,
        public array $data,
    ) {}
}
