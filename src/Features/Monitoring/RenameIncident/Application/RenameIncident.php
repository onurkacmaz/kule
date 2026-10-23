<?php

namespace Features\Monitoring\RenameIncident\Application;

use App\Models\Organization;

class RenameIncident
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
        public ?string $title,
    ) {}
}
