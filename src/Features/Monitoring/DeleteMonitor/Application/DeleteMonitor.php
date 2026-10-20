<?php

namespace Features\Monitoring\DeleteMonitor\Application;

use App\Models\Organization;

class DeleteMonitor
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
    ) {}
}
