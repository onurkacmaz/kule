<?php

namespace Features\Monitoring\GetIncident\Application;

use App\Models\Organization;

class GetIncident
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
    ) {}
}
