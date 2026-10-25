<?php

namespace Features\Monitoring\UpdateMaintenanceWindow\Application;

use App\Models\Organization;

class UpdateMaintenanceWindow
{
    public function __construct(
        public Organization $organization,
        public string $windowId,
        public array $data,
    ) {}
}
