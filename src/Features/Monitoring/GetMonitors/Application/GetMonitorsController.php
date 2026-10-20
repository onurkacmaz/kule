<?php

namespace Features\Monitoring\GetMonitors\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Monitors')]
class GetMonitorsController
{
    /**
     * List the organization's monitors.
     *
     * Supports `search` (name or URL), `status`, `type`, `paused`, `page` and
     * `per_page` (max 100).
     */
    public function __invoke(GetMonitorsRequest $request, GetMonitorsHandler $handler): JsonResource
    {
        $monitors = $handler(
            command: new GetMonitors(
                organization: TenantContext::getOrganization(),
                search: $request->validated('search'),
                status: $request->validated('status'),
                type: $request->validated('type'),
                paused: $request->has('paused') ? $request->boolean('paused') : null,
                page: Pagination::page($request),
                perPage: Pagination::perPage($request),
            )
        );

        return $monitors->toResourceCollection(MonitorResource::class)->additional([
            'status' => 'success',
            'message' => 'Monitors fetched successfully',
        ]);
    }
}
