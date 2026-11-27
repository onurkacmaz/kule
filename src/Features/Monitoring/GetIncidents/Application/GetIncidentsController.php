<?php

namespace Features\Monitoring\GetIncidents\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\IncidentResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\Pagination;
use Infrastructure\Tenant\TenantContext;

#[Group('Incidents')]
class GetIncidentsController
{
    /**
     * List the organization's incidents, newest first.
     *
     * Supports `status` (open, resolved), `monitor_id`, `include_deleted`, `page` and `per_page`.
     * Incidents of deleted monitors are left out unless `include_deleted` is true.
     */
    public function __invoke(GetIncidentsRequest $request, GetIncidentsHandler $handler): JsonResource
    {
        $incidents = $handler(
            command: new GetIncidents(
                organization: TenantContext::getOrganization(),
                status: $request->validated('status'),
                monitorId: $request->validated('monitor_id'),
                page: Pagination::page($request),
                perPage: Pagination::perPage($request),
                includeDeleted: $request->boolean('include_deleted'),
            )
        );

        return $incidents->toResourceCollection(IncidentResource::class)->additional([
            'status' => 'success',
            'message' => __('Incidents fetched successfully'),
        ]);
    }
}
