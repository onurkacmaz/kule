<?php

namespace Features\Monitoring\RotateOnCallIcalToken\Application;

use App\Models\Organization;

class RotateOnCallIcalToken
{
    public function __construct(
        public Organization $organization,
        public string $id,
    ) {}
}
