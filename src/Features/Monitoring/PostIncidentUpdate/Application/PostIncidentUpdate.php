<?php

namespace Features\Monitoring\PostIncidentUpdate\Application;

use App\Models\Organization;
use App\Models\User;
use Features\Monitoring\Shared\Enums\IncidentUpdateStatus;

class PostIncidentUpdate
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
        public User $user,
        public IncidentUpdateStatus $status,
        public string $message,
    ) {}
}
