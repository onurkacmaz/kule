<?php

namespace Features\Monitoring\DeleteIncidentUpdate\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Incidents')]
class DeleteIncidentUpdateController
{
    /**
     * Delete an incident update.
     *
     * It disappears from the app and the public status pages.
     */
    public function __invoke(string $incidentId, string $incidentUpdateId, DeleteIncidentUpdateHandler $handler): Response
    {
        $handler(
            command: new DeleteIncidentUpdate(
                organization: TenantContext::getOrganization(),
                incidentId: $incidentId,
                updateId: $incidentUpdateId,
            )
        );

        return response()->noContent();
    }
}
