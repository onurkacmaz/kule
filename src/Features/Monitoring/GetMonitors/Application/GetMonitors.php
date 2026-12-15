<?php

namespace Features\Monitoring\GetMonitors\Application;

use App\Models\Organization;

class GetMonitors
{
    public function __construct(
        public Organization $organization,
        public ?string $search,
        public ?string $status,
        public ?string $type,
        public ?bool $paused,
        public ?string $tag,
        public ?int $expiringWithin,
        public int $page,
        public int $perPage,
        public bool $searchTargets = true,
    ) {}
}
