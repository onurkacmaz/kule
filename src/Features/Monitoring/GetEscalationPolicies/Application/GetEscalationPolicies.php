<?php

namespace Features\Monitoring\GetEscalationPolicies\Application;

use App\Models\Organization;

class GetEscalationPolicies
{
    public function __construct(
        public Organization $organization,
    ) {}
}
