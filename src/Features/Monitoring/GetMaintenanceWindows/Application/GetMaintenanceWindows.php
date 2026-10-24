<?php

namespace Features\Monitoring\GetMaintenanceWindows\Application;

use App\Models\Organization;

class GetMaintenanceWindows
{
    public function __construct(
        public Organization $organization,
        public ?string $status,
    ) {}
}
