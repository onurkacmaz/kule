<?php

namespace Features\StatusPage\GetPublicStatusPage\Application;

use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Features\StatusPage\Shared\Support\StatusPageCache;

class GetPublicStatusPageHandler
{
    public function __construct(
        private readonly PublicStatusPageBuilder $builder
    ) {}

    public function __invoke(GetPublicStatusPage $command): array
    {
        $page = PublicStatusPageAccess::bySlug($command->slug);
        PublicStatusPageAccess::ensureAllowed($page, $command->token);

        return StatusPageCache::remember($page, fn () => $this->builder->build($page));
    }
}
