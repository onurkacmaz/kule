<?php

namespace Features\Monitoring\GetIncident\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;

class GetIncidentHandler
{
    public function __invoke(GetIncident $command): Incident
    {
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($command->organization->id)
            ->with(['monitor', 'updates'])
            ->findOrFail($command->incidentId);

        return $incident;
    }
}
