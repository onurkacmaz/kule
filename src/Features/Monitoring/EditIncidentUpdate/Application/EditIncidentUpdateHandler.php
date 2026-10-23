<?php

namespace Features\Monitoring\EditIncidentUpdate\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;

class EditIncidentUpdateHandler
{
    public function __invoke(EditIncidentUpdate $command): IncidentUpdate
    {
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($command->organization->id)
            ->findOrFail($command->incidentId);

        /** @var IncidentUpdate $update */
        $update = $incident->updates()->findOrFail($command->updateId);
        $update->fill($command->data)->save();

        return $update;
    }
}
