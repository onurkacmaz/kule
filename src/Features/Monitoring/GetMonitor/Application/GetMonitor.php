<?php

namespace Features\Monitoring\GetMonitor\Application;

use App\Models\Organization;

class GetMonitor
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
    ) {}
}
