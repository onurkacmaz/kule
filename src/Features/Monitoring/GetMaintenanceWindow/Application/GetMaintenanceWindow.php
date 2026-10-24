<?php

namespace Features\Monitoring\GetMaintenanceWindow\Application;

use App\Models\Organization;

class GetMaintenanceWindow
{
    public function __construct(
        public Organization $organization,
        public string $windowId,
    ) {}
}
