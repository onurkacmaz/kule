<?php

namespace Features\Monitoring\GetMonitoringUsage\Application;

use App\Models\Organization;

class GetMonitoringUsage
{
    public function __construct(
        public Organization $organization,
    ) {}
}
