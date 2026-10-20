<?php

namespace Features\Monitoring\CreateMonitor\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Shared\Enums\MonitorType;

class CreateMonitor
{
    public function __construct(
        public Organization $organization,
        public User $creator,
        public MonitorType $type,
        public array $attributes,
    ) {}
}
