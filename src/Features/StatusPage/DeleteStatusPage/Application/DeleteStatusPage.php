<?php

namespace Features\StatusPage\DeleteStatusPage\Application;

use App\Models\Organization;

class DeleteStatusPage
{
    public function __construct(
        public Organization $organization,
        public string $statusPageId,
    ) {}
}
