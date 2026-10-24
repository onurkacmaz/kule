<?php

namespace Features\Monitoring\DeleteOnCallSchedule\Application;

use App\Models\Organization;

class DeleteOnCallSchedule
{
    public function __construct(
        public Organization $organization,
        public string $id,
    ) {}
}
