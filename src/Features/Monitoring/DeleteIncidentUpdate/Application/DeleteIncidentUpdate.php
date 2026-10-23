<?php

namespace Features\Monitoring\DeleteIncidentUpdate\Application;

use App\Models\Organization;

class DeleteIncidentUpdate
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
        public string $updateId,
    ) {}
}
