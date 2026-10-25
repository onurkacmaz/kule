<?php

namespace Features\Monitoring\GetNotificationChannels\Application;

use App\Models\Organization;

class GetNotificationChannels
{
    public function __construct(
        public Organization $organization,
    ) {}
}
