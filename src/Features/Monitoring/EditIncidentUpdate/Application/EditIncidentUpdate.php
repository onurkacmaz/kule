<?php

namespace Features\Monitoring\EditIncidentUpdate\Application;

use App\Models\Organization;

class EditIncidentUpdate
{
    /**
     * @param  array{status?: string, message?: string}  $data
     */
    public function __construct(
        public Organization $organization,
        public string $incidentId,
        public string $updateId,
        public array $data,
    ) {}
}
