<?php

namespace Features\Monitoring\UpdateOnCallSchedule\Application;

use App\Models\Organization;

class UpdateOnCallSchedule
{
    public function __construct(
        public Organization $organization,
        public string $id,
        public array $data,
    ) {}
}
