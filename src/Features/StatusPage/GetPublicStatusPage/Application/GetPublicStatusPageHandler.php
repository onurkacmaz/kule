<?php

namespace Features\StatusPage\GetPublicStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Features\StatusPage\Shared\Support\StatusPageCache;

class GetPublicStatusPageHandler
{
    public function __construct(
        private readonly PublicStatusPageBuilder $builder
    ) {}

    public function __invoke(GetPublicStatusPage $command): array
    {
        /** @var StatusPage $page */
        $page = StatusPage::query()
            ->withoutOrganization()
            ->where('slug', $command->slug)
            ->where('is_public', true)
            ->whereHas('organization', fn ($query) => $query->where('is_active', true))
            ->firstOrFail();

        return StatusPageCache::remember($page, fn () => $this->builder->build($page));
    }
}
