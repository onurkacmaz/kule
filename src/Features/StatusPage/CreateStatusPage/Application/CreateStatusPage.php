<?php

namespace Features\StatusPage\CreateStatusPage\Application;

use App\Models\Organization;

class CreateStatusPage
{
    public function __construct(
        public Organization $organization,
        public array $data,
    ) {}
}
