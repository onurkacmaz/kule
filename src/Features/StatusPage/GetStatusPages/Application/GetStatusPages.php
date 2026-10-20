<?php

namespace Features\StatusPage\GetStatusPages\Application;

use App\Models\Organization;

class GetStatusPages
{
    public function __construct(
        public Organization $organization,
        public int $page,
        public int $perPage,
    ) {}
}
