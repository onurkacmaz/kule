<?php

namespace Features\Monitoring\GetOnCallSchedules\Application;

use App\Models\Organization;

class GetOnCallSchedules
{
    public function __construct(
        public Organization $organization,
    ) {}
}
