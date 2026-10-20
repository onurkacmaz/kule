<?php

namespace Features\Monitoring\GetMonitorUptime\Application;

use App\Models\Organization;

class GetMonitorUptime
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
        public int $days,
    ) {}
}
