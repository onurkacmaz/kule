<?php

namespace Features\Monitoring\CreateOnCallSchedule\Application;

use App\Models\Organization;
use App\Models\User;

class CreateOnCallSchedule
{
    public function __construct(
        public Organization $organization,
        public User $creator,
        public array $data,
    ) {}
}
