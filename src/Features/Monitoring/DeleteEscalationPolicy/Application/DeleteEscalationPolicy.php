<?php

namespace Features\Monitoring\DeleteEscalationPolicy\Application;

use App\Models\Organization;

class DeleteEscalationPolicy
{
    public function __construct(
        public Organization $organization,
        public string $id,
    ) {}
}
