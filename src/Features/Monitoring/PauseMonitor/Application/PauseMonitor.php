<?php

namespace Features\Monitoring\PauseMonitor\Application;

use App\Models\Organization;

class PauseMonitor
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
    ) {}
}
