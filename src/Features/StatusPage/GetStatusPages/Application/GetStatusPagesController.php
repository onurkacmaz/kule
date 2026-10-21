<?php

namespace Features\StatusPage\GetStatusPages\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Status Pages')]
class GetStatusPagesController
{
    /**
     * List the organization's status pages.
     */
    public function __invoke(Request $request, GetStatusPagesHandler $handler): JsonResource
    {
        $pages = $handler(
            command: new GetStatusPages(
                organization: TenantContext::getOrganization(),
                page: Pagination::page($request),
                perPage: Pagination::perPage($request),
            )
        );

        return $pages->toResourceCollection(StatusPageResource::class)->additional([
            'status' => 'success',
            'message' => __('Status pages fetched successfully'),
        ]);
    }
}
