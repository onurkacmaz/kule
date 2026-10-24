<?php

namespace Features\StatusPage\SetCustomDomain\Application;

use App\Models\Organization;

class SetCustomDomain
{
    public function __construct(
        public Organization $organization,
        public string $statusPageId,
        public string $domain,
    ) {}
}
