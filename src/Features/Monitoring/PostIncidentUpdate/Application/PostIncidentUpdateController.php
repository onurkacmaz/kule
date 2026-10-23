<?php

namespace Features\Monitoring\PostIncidentUpdate\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Enums\IncidentUpdateStatus;
use Features\Monitoring\Shared\Resources\IncidentUpdateResource;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('Incidents')]
class PostIncidentUpdateController
{
    /**
     * Post an update on an incident.
     *
     * Tells the visitors of the monitor's status pages what is going on:
     * `investigating`, `identified`, `monitoring` or `resolved`, with a
     * message. The status is what the team says; the incident itself is
     * still resolved when the monitor comes back up.
     */
    public function __invoke(PostIncidentUpdateRequest $request, string $incidentId, PostIncidentUpdateHandler $handler): JsonResponse
    {
        $update = $handler(
            command: new PostIncidentUpdate(
                organization: TenantContext::getOrganization(),
                incidentId: $incidentId,
                user: $request->user(),
                status: IncidentUpdateStatus::from($request->validated('status')),
                message: $request->validated('message'),
            )
        );

        return (new IncidentUpdateResource($update))->additional([
            'status' => 'success',
            'message' => __('Incident update posted successfully'),
        ])->response()->setStatusCode(201);
    }
}
