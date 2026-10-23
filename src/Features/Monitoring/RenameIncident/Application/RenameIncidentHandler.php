<?php

namespace Features\Monitoring\RenameIncident\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;

class RenameIncidentHandler
{
    public function __invoke(RenameIncident $command): Incident
    {
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($command->organization->id)
            ->with(['monitor', 'updates'])
            ->findOrFail($command->incidentId);

        $incident->forceFill(['title' => $command->title])->save();

        return $incident;
    }
}
