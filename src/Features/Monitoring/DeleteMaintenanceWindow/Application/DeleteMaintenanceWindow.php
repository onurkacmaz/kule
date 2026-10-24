<?php

namespace Features\Monitoring\DeleteMaintenanceWindow\Application;

use App\Models\Organization;

class DeleteMaintenanceWindow
{
    public function __construct(
        public Organization $organization,
        public string $windowId,
    ) {}
}
