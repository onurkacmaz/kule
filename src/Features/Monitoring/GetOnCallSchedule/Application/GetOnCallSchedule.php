<?php

namespace Features\Monitoring\GetOnCallSchedule\Application;

use App\Models\Organization;

class GetOnCallSchedule
{
    public function __construct(
        public Organization $organization,
        public string $id,
    ) {}
}
