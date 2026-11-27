<?php

namespace Features\Monitoring\GetIncidents\Application;

use App\Models\Organization;

class GetIncidents
{
    public function __construct(
        public Organization $organization,
        public ?string $status,
        public ?string $monitorId,
        public int $page,
        public int $perPage,
        public bool $includeDeleted = false,
    ) {}
}
