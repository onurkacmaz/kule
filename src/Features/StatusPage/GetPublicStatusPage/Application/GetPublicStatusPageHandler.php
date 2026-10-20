<?php

namespace Features\StatusPage\GetPublicStatusPage\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Infrastructure\Cache\CacheService;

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

        // CacheService cannot forget arbitrary keys, so the page is cached
        // for a short time instead of being invalidated on changes.
        return CacheService::remember(
            "status-page:{$page->id}",
            fn () => $this->builder->build($page),
            (int) config('monitoring.status_page_cache_seconds', 30),
        );
    }
}
