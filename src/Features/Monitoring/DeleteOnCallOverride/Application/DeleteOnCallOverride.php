<?php

namespace Features\Monitoring\DeleteOnCallOverride\Application;

use App\Models\Organization;

class DeleteOnCallOverride
{
    public function __construct(
        public Organization $organization,
        public string $scheduleId,
        public string $overrideId,
    ) {}
}
