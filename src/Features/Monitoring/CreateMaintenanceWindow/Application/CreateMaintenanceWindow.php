<?php

namespace Features\Monitoring\CreateMaintenanceWindow\Application;

use App\Models\Organization;
use App\Models\User;

class CreateMaintenanceWindow
{
    public function __construct(
        public Organization $organization,
        public User $creator,
        public array $data,
    ) {}
}
