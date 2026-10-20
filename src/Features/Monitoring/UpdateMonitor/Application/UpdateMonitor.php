<?php

namespace Features\Monitoring\UpdateMonitor\Application;

use App\Models\Organization;

class UpdateMonitor
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
        public array $data,
    ) {}
}
