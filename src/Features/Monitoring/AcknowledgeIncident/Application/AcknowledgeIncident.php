<?php

namespace Features\Monitoring\AcknowledgeIncident\Application;

use App\Models\Organization;
use App\Models\User;

class AcknowledgeIncident
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
        public User $user,
        public ?string $note,
    ) {}
}
