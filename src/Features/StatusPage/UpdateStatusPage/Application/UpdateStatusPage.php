<?php

namespace Features\StatusPage\UpdateStatusPage\Application;

use App\Models\Organization;

class UpdateStatusPage
{
    public function __construct(
        public Organization $organization,
        public string $statusPageId,
        public array $data,
    ) {}
}
