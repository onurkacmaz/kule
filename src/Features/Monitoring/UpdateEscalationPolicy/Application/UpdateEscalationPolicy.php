<?php

namespace Features\Monitoring\UpdateEscalationPolicy\Application;

use App\Models\Organization;

class UpdateEscalationPolicy
{
    public function __construct(
        public Organization $organization,
        public string $id,
        public array $data,
    ) {}
}
