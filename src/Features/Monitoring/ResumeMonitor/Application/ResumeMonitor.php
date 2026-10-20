<?php

namespace Features\Monitoring\ResumeMonitor\Application;

use App\Models\Organization;

class ResumeMonitor
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
    ) {}
}
