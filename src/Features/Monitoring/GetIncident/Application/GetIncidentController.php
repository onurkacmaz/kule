<?php

namespace Features\Monitoring\GetIncident\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\IncidentResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Incidents')]
class GetIncidentController
{
    /**
     * Get an incident.
     */
    public function __invoke(string $incidentId, GetIncidentHandler $handler): JsonResource
    {
        $incident = $handler(
            command: new GetIncident(
                organization: TenantContext::getOrganization(),
                incidentId: $incidentId,
            )
        );

        return (new IncidentResource($incident))->additional([
            'status' => 'success',
            'message' => __('Incident fetched successfully'),
        ]);
    }
}
