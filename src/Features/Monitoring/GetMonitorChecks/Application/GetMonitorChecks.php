<?php

namespace Features\Monitoring\GetMonitorChecks\Application;

use App\Models\Organization;

class GetMonitorChecks
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
        public ?string $status,
        public int $page,
        public int $perPage,
    ) {}
}
