<?php

namespace Features\Monitoring\CreateOnCallOverride\Application;

use App\Models\Organization;
use App\Models\User;

class CreateOnCallOverride
{
    public function __construct(
        public Organization $organization,
        public User $creator,
        public string $scheduleId,
        public array $data,
    ) {}
}
