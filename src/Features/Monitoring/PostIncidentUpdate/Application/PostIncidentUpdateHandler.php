<?php

namespace Features\Monitoring\PostIncidentUpdate\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;

class PostIncidentUpdateHandler
{
    public function __invoke(PostIncidentUpdate $command): IncidentUpdate
    {
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($command->organization->id)
            ->findOrFail($command->incidentId);

        return $incident->updates()->create([
            'organization_id' => $incident->organization_id,
            'status' => $command->status,
            'message' => $command->message,
            'created_by' => $command->user->id,
        ]);
    }
}
