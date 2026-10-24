<?php

namespace Features\Monitoring\GetEscalationPolicy\Application;

use App\Models\Organization;

class GetEscalationPolicy
{
    public function __construct(
        public Organization $organization,
        public string $id,
    ) {}
}
