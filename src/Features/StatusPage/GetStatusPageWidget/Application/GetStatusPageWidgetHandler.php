<?php

namespace Features\StatusPage\GetStatusPageWidget\Application;

use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Features\StatusPage\Shared\Support\PublicStatusPageBuilder;
use Features\StatusPage\Shared\Support\StatusPageCache;

class GetStatusPageWidgetHandler
{
    public function __construct(private readonly PublicStatusPageBuilder $builder) {}

    /**
     * @return array{status: string, name: string, url: string, updated_at: string}
     */
    public function __invoke(GetStatusPageWidget $command): array
    {
        $page = PublicStatusPageAccess::bySlug($command->slug);

        if ($page->isPrivate()) {
            PublicStatusPageAccess::notFound();
        }

        $data = StatusPageCache::remember($page, fn (): array => $this->builder->build($page));

        return [
            'status' => $data['status'],
            'name' => $data['title'],
            'url' => $page->publicUrl(),
            'updated_at' => $data['generated_at'],
        ];
    }
}
