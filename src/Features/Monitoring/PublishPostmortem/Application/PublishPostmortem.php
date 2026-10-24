<?php

namespace Features\Monitoring\PublishPostmortem\Application;

use App\Models\Organization;

class PublishPostmortem
{
    public function __construct(
        public Organization $organization,
        public string $incidentId,
        public ?string $postmortem,
        public bool $published,
    ) {}
}
