<?php

namespace Features\Monitoring\GetOnCallIcalLink\Application;

use App\Models\Organization;

class GetOnCallIcalLink
{
    public function __construct(
        public Organization $organization,
        public string $id,
    ) {}
}
