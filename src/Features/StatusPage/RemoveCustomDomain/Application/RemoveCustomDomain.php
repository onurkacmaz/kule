<?php

namespace Features\StatusPage\RemoveCustomDomain\Application;

use App\Models\Organization;

class RemoveCustomDomain
{
    public function __construct(
        public Organization $organization,
        public string $statusPageId,
    ) {}
}
