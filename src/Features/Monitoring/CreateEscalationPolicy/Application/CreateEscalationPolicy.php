<?php

namespace Features\Monitoring\CreateEscalationPolicy\Application;

use App\Models\Organization;
use App\Models\User;

class CreateEscalationPolicy
{
    public function __construct(
        public Organization $organization,
        public User $creator,
        public array $data,
    ) {}
}
