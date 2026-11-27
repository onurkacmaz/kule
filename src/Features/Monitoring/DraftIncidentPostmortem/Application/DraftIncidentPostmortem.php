<?php

namespace Features\Monitoring\DraftIncidentPostmortem\Application;

use App\Models\Organization;

class DraftIncidentPostmortem
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
    ) {}
}
