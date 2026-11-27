<?php

namespace Features\Monitoring\GetCheckScreenshot\Application;

use App\Models\Organization;

class GetCheckScreenshot
{
    public function __construct(
        public Organization $organization,
        public string $monitorId,
        public string $checkId,
    ) {}
}
