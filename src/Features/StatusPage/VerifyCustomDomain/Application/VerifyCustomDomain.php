<?php

namespace Features\StatusPage\VerifyCustomDomain\Application;

use App\Models\Organization;

class VerifyCustomDomain
{
    public function __construct(
        public Organization $organization,
        public string $statusPageId,
    ) {}
}
