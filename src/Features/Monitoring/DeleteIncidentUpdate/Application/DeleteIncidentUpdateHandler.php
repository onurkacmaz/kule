<?php

namespace Features\Monitoring\DeleteIncidentUpdate\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;

class DeleteIncidentUpdateHandler
{
    public function __invoke(DeleteIncidentUpdate $command): void
    {
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($command->organization->id)
            ->findOrFail($command->incidentId);

        $incident->updates()->findOrFail($command->updateId)->delete();
    }
}
