<?php

namespace Features\StatusPage\GetStatusPage\Application;

use App\Models\Organization;

class GetStatusPage
{
    public function __construct(
        public Organization $organization,
        public string $statusPageId,
    ) {}
}
