<?php

namespace Features\Monitoring\RenameIncident\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\IncidentResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Incidents')]
class RenameIncidentController
{
    /**
     * Rename an incident.
     *
     * The title is shown in the app and on the public status pages instead of
     * the monitor's name. `null` goes back to the monitor's name.
     */
    public function __invoke(RenameIncidentRequest $request, string $incidentId, RenameIncidentHandler $handler): JsonResource
    {
        $incident = $handler(
            command: new RenameIncident(
                organization: TenantContext::getOrganization(),
                incidentId: $incidentId,
                title: $request->validated('title'),
            )
        );

        return (new IncidentResource($incident))->additional([
            'status' => 'success',
            'message' => __('Incident updated successfully'),
        ]);
    }
}
