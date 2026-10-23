<?php

namespace Features\Monitoring\EditIncidentUpdate\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\IncidentUpdateResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Incidents')]
class EditIncidentUpdateController
{
    /**
     * Edit an incident update.
     *
     * Fixes the status or the message of an update already posted.
     */
    public function __invoke(EditIncidentUpdateRequest $request, string $incidentId, string $incidentUpdateId, EditIncidentUpdateHandler $handler): JsonResource
    {
        $update = $handler(
            command: new EditIncidentUpdate(
                organization: TenantContext::getOrganization(),
                incidentId: $incidentId,
                updateId: $incidentUpdateId,
                data: $request->validated(),
            )
        );

        return (new IncidentUpdateResource($update))->additional([
            'status' => 'success',
            'message' => __('Incident update edited successfully'),
        ]);
    }
}
